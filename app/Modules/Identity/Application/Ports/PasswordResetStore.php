<?php

declare(strict_types=1);

namespace App\Modules\Identity\Application\Ports;

interface PasswordResetStore
{
    /**
     * Issue a hashed one-time expiring reset token for an active account inside a single transaction
     * along with audit and outbox entries (containing zero plaintext token material).
     * Returns null for unknown/inactive accounts without leaking existence.
     *
     * @return array{user_id: int, email: string, locale: string, plain_token: string, expires_at: string}|null
     */
    public function issueToken(string $email, int $ttlMinutes, string $ip): ?array;

    /**
     * Validate, expire-check, and single-use consume a reset token atomically; update password,
     * rotate remember_token, revoke all Sanctum tokens, and record audit/outbox events.
     * Returns the affected user ID.
     */
    public function consumeAndReset(
        string $email,
        #[\SensitiveParameter] string $plainToken,
        #[\SensitiveParameter] string $newPassword,
        int $ttlMinutes,
        string $ip,
    ): int;
}
