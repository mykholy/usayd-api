<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Persistence;

use App\Models\User;
use App\Modules\Identity\Application\Ports\PasswordResetStore;
use App\Modules\Identity\Domain\Exceptions\InvalidPasswordResetToken;
use App\Modules\Identity\Domain\Exceptions\PasswordResetTokenExpired;
use App\Services\Audit\AuditLogger;
use App\Services\Outbox\TransactionalOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

final readonly class EloquentPasswordResetStore implements PasswordResetStore
{
    public function __construct(private TransactionalOutboxService $outbox) {}

    public function issueToken(string $email, int $ttlMinutes, string $ip): ?array
    {
        $ttl = max(1, $ttlMinutes);
        $emailHash = hash('sha256', $email);

        return DB::transaction(function () use ($email, $emailHash, $ttl): ?array {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            $issued = null;

            // Always emit a privacy-safe audit record without leaking whether the account exists.
            AuditLogger::log(
                action: 'auth.password_reset.requested',
                subjectType: 'auth',
                subjectId: $emailHash,
                purpose: 'Account recovery request (non-enumerating)',
                metadata: ['ttl_minutes' => $ttl],
            );

            if ($user instanceof User && $user->status === 'active') {
                $plainToken = bin2hex(random_bytes(32));
                $tokenHash = hash('sha256', $plainToken);
                $now = CarbonImmutable::now('UTC');
                $expiresAt = $now->addMinutes($ttl);

                DB::table('password_reset_tokens')->where('email', $email)->delete();
                DB::table('password_reset_tokens')->insert([
                    'email' => $email,
                    'token' => $tokenHash,
                    'created_at' => $now->toDateTimeString(),
                ]);

                $locale = in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar';

                // Zero plaintext token material in outbox payload.
                $this->outbox->record(
                    eventType: 'auth.password_reset.requested',
                    aggregateType: 'user',
                    aggregateId: (string) $user->id,
                    payload: [
                        'user_id' => (int) $user->id,
                        'locale' => $locale,
                        'expires_at' => $expiresAt->toIso8601String(),
                    ],
                );

                $issued = [
                    'user_id' => (int) $user->id,
                    'email' => $email,
                    'locale' => $locale,
                    'plain_token' => $plainToken,
                    'expires_at' => $expiresAt->toIso8601String(),
                ];
            } else {
                // Equalize hashing work for non-existent/inactive accounts.
                hash('sha256', bin2hex(random_bytes(32)));
            }

            return $issued;
        });
    }

    public function consumeAndReset(
        string $email,
        #[\SensitiveParameter] string $plainToken,
        #[\SensitiveParameter] string $newPassword,
        int $ttlMinutes,
        string $ip,
    ): int {
        $ttl = max(1, $ttlMinutes);
        $candidateHash = hash('sha256', $plainToken);
        $dummyHash = hash('sha256', 'usayd-invalid-reset-token-constant');

        $result = DB::transaction(function () use ($email, $candidateHash, $dummyHash, $newPassword, $ttl): int|Throwable {
            // Consistent lock order: user -> password_reset_tokens.
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            $row = DB::table('password_reset_tokens')->where('email', $email)->lockForUpdate()->first();

            $storedHash = is_object($row) && is_string($row->token) ? $row->token : $dummyHash;
            $matches = hash_equals($storedHash, $candidateHash);

            if (! is_object($row) || ! $matches || ! $user instanceof User) {
                return new InvalidPasswordResetToken;
            }

            $createdAt = $row->created_at !== null
                ? CarbonImmutable::parse((string) $row->created_at, 'UTC')
                : null;

            if ($createdAt === null || $createdAt->addMinutes($ttl)->isPast()) {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return new PasswordResetTokenExpired;
            }

            if ($user->status !== 'active') {
                DB::table('password_reset_tokens')->where('email', $email)->delete();

                return new InvalidPasswordResetToken;
            }

            $user->forceFill([
                'password' => Hash::make($newPassword),
                'remember_token' => Str::random(60),
            ])->save();

            DB::table('password_reset_tokens')->where('email', $email)->delete();
            $user->tokens()->delete();

            AuditLogger::log(
                action: 'auth.password_reset.completed',
                subjectType: 'user',
                subjectId: (string) $user->id,
                purpose: 'Password reset completed; all tokens revoked',
            );

            $this->outbox->record(
                eventType: 'auth.password_reset.completed',
                aggregateType: 'user',
                aggregateId: (string) $user->id,
                payload: [
                    'user_id' => (int) $user->id,
                    'locale' => in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar',
                    'completed_at' => CarbonImmutable::now('UTC')->toIso8601String(),
                ],
            );

            return (int) $user->id;
        });

        // Throw after commit so expired/invalid token cleanup persists.
        if ($result instanceof Throwable) {
            throw $result;
        }

        return $result;
    }
}
