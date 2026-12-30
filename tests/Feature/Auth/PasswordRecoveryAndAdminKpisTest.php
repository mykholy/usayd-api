<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\AuditEvent;
use App\Models\OutboxMessage;
use App\Models\User;
use App\Modules\Identity\Application\Ports\PasswordResetNotifier;
use App\Modules\Identity\Application\Ports\PasswordResetStore;
use App\Modules\Identity\Application\Ports\SessionAuthenticator;
use App\Services\Auth\TokenService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

final class PasswordRecoveryAndAdminKpisTest extends TestCase
{
    use RefreshDatabase;

    private function seedResetToken(User $user, string $plainToken, ?CarbonImmutable $createdAt = null): void
    {
        DB::table('password_reset_tokens')->where('email', $user->email)->delete();
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email,
            'token' => hash('sha256', $plainToken),
            'created_at' => ($createdAt ?? CarbonImmutable::now('UTC'))->toDateTimeString(),
        ]);
    }

    public function test_forgot_password_is_non_enumerating_hashes_token_and_never_leaks_secrets(): void
    {
        $user = User::factory()->create([
            'email' => 'recover@example.test',
            'status' => 'active',
            'locale' => 'ar',
        ]);
        $suspended = User::factory()->create([
            'email' => 'suspended-recover@example.test',
            'status' => 'suspended',
        ]);

        // Existing active user -> 202 neutral message.
        $existingEn = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.101'])
            ->postJson('/api/v1/auth/password/forgot', [
                'email' => '  RECOVER@example.test  ',
            ], ['Accept-Language' => 'en'])
            ->assertStatus(202)
            ->assertHeader('Content-Language', 'en');

        // Unknown email -> identical 202 status and message.
        $missingEn = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.102'])
            ->postJson('/api/v1/auth/password/forgot', [
                'email' => 'does-not-exist@example.test',
            ], ['Accept-Language' => 'en'])
            ->assertStatus(202);

        $this->assertSame($existingEn->json('status'), $missingEn->json('status'));
        $this->assertSame($existingEn->json('message'), $missingEn->json('message'));

        // Suspended account -> identical 202 response, no token issued.
        $suspendedAr = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.103'])
            ->postJson('/api/v1/auth/password/forgot', [
                'email' => $suspended->email,
            ], ['Accept-Language' => 'ar'])
            ->assertStatus(202)
            ->assertHeader('Content-Language', 'ar');
        $this->assertSame(__('identity.password_reset_requested', [], 'ar'), $suspendedAr->json('message'));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $suspended->email]);

        // Stored token is a 64-hex SHA-256 hash and never leaked in HTTP/outbox/audit.
        $row = DB::table('password_reset_tokens')->where('email', $user->email)->first();
        $this->assertNotNull($row);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $row->token);
        $this->assertStringNotContainsString((string) $row->token, $existingEn->getContent());

        $outbox = OutboxMessage::query()->where('event_type', 'auth.password_reset.requested')->first();
        $this->assertNotNull($outbox);
        $this->assertArrayNotHasKey('token', $outbox->payload);
        $this->assertArrayNotHasKey('token_hash', $outbox->payload);
        $this->assertSame((int) $user->id, $outbox->payload['user_id']);
        $this->assertSame(1, OutboxMessage::query()->where('event_type', 'auth.password_reset.requested')->count());

        $audit = AuditEvent::query()->where('action', 'auth.password_reset.requested')->first();
        $this->assertNotNull($audit);
        $this->assertSame(hash('sha256', $user->email), $audit->subject_id);
        $this->assertStringNotContainsString((string) $row->token, json_encode($audit->metadata));

        // Re-requesting replaces the previous token hash.
        $firstHash = (string) $row->token;
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.104'])
            ->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertStatus(202);
        $secondHash = (string) DB::table('password_reset_tokens')->where('email', $user->email)->value('token');
        $this->assertNotSame($firstHash, $secondHash);
    }

    public function test_forgot_and_reset_endpoints_are_rate_limited(): void
    {
        $forgotIp = '198.51.100.110';
        for ($i = 1; $i <= 3; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $forgotIp])
                ->postJson('/api/v1/auth/password/forgot', ['email' => 'rl-forgot@example.test'])
                ->assertStatus(202);
        }
        $this->withServerVariables(['REMOTE_ADDR' => $forgotIp])
            ->postJson('/api/v1/auth/password/forgot', ['email' => 'rl-forgot@example.test'], ['Accept-Language' => 'en'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'RATE_LIMITED');

        $resetIp = '198.51.100.111';
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $resetIp])
                ->postJson('/api/v1/auth/password/reset', [
                    'email' => 'rl-reset@example.test',
                    'token' => str_repeat('a', 64),
                    'password' => 'NewStrongPass123!',
                ])->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => $resetIp])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => 'rl-reset@example.test',
                'token' => str_repeat('a', 64),
                'password' => 'NewStrongPass123!',
            ], ['Accept-Language' => 'ar'])
            ->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'RATE_LIMITED');
    }

    public function test_reset_password_updates_password_is_single_use_and_revokes_all_tokens_and_sessions(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create([
            'email' => 'reset-ok@example.test',
            'password' => Hash::make('OldPassword123!'),
            'status' => 'active',
        ]);
        $other = User::factory()->create(['status' => 'active']);
        $oldRemember = $user->remember_token;

        $oldTokens = app(TokenService::class)->issueTokens($user, 'old-device');
        DB::table('sessions')->insert([
            ['id' => 'rst-user-1', 'user_id' => $user->id, 'payload' => 'a', 'last_activity' => time()],
            ['id' => 'rst-other-1', 'user_id' => $other->id, 'payload' => 'b', 'last_activity' => time()],
        ]);

        $delivered = null;
        $this->app->instance(PasswordResetNotifier::class, new class($delivered) implements PasswordResetNotifier
        {
            public function __construct(public ?string &$token) {}

            public function sendResetLink(int $userId, string $email, string $locale, #[\SensitiveParameter] string $plainToken, string $expiresAt): void
            {
                $this->token = $plainToken;
            }
        });

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.119'])
            ->postJson('/api/v1/auth/password/forgot', ['email' => $user->email])
            ->assertStatus(202);
        $this->assertIsString($delivered);
        $plainToken = $delivered;

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.120'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => ' RESET-OK@example.test ',
                'token' => $plainToken,
                'password' => 'BrandNewPass456!',
                'password_confirmation' => 'BrandNewPass456!',
            ], ['Accept-Language' => 'en'])
            ->assertOk()
            ->assertJsonPath('status', 'success');

        // Token is deleted (single-use), password changed, remember_token rotated.
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);
        $fresh = $user->fresh();
        $this->assertTrue(Hash::check('BrandNewPass456!', $fresh->password));
        $this->assertFalse(Hash::check('OldPassword123!', $fresh->password));
        $this->assertNotSame($oldRemember, $fresh->remember_token);

        // Prior Sanctum tokens and DB sessions revoked (other user untouched).
        $this->assertSame(0, $fresh->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['id' => 'rst-user-1']);
        $this->assertDatabaseHas('sessions', ['id' => 'rst-other-1', 'user_id' => $other->id]);

        $this->app['auth']->forgetGuards();
        $this->withToken($oldTokens['access_token'])->getJson('/api/v1/me')->assertUnauthorized();

        // Audit + outbox recorded with zero secret leakage.
        $this->assertDatabaseHas('audit_events', [
            'action' => 'auth.password_reset.completed',
            'subject_type' => 'user',
            'subject_id' => (string) $user->id,
        ]);
        $outbox = OutboxMessage::query()->where('event_type', 'auth.password_reset.completed')->first();
        $this->assertNotNull($outbox);
        $this->assertStringNotContainsString($plainToken, json_encode($outbox->payload));
        $this->assertStringNotContainsString('BrandNewPass456!', json_encode($outbox->payload));

        // Reusing the same token must fail with 422.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.121'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => $user->email,
                'token' => $plainToken,
                'password' => 'AnotherPass789!',
            ], ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PASSWORD_RESET_TOKEN_INVALID');

        // Login works with new password only.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.122'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'OldPassword123!'])
            ->assertUnauthorized();
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.122'])
            ->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'BrandNewPass456!'])
            ->assertOk();
    }

    public function test_reset_password_negative_cases_expired_wrong_email_suspended_and_validation(): void
    {
        $user = User::factory()->create(['email' => 'neg@example.test', 'status' => 'active']);
        $expiredToken = bin2hex(random_bytes(32));
        $this->seedResetToken($user, $expiredToken, CarbonImmutable::now('UTC')->subMinutes(31));

        // Expired token returns localized 410 and cleans up DB row.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.130'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => $user->email,
                'token' => $expiredToken,
                'password' => 'ValidNewPass123!',
            ], ['Accept-Language' => 'ar'])
            ->assertStatus(410)
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('code', 'PASSWORD_RESET_TOKEN_EXPIRED');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        // Valid token with wrong email returns 422 PASSWORD_RESET_TOKEN_INVALID.
        $validToken = bin2hex(random_bytes(32));
        $this->seedResetToken($user, $validToken);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.131'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => 'wrong@example.test',
                'token' => $validToken,
                'password' => 'ValidNewPass123!',
            ], ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PASSWORD_RESET_TOKEN_INVALID');

        // Suspended account cannot reset password and token is cleaned up.
        $user->update(['status' => 'suspended']);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.132'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => $user->email,
                'token' => $validToken,
                'password' => 'ValidNewPass123!',
            ], ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertJsonPath('code', 'PASSWORD_RESET_TOKEN_INVALID');
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $user->email]);

        // Weak password and mismatched confirmation return 422.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.133'])
            ->postJson('/api/v1/auth/password/reset', [
                'email' => $user->email,
                'token' => $validToken,
                'password' => 'short',
                'password_confirmation' => 'different',
            ])->assertUnprocessable()
            ->assertJsonStructure(['errors' => ['password', 'password_confirmation']]);
    }

    public function test_fault_isolation_preserves_non_enumeration_and_committed_reset(): void
    {
        $user = User::factory()->create(['email' => 'fault@example.test', 'status' => 'active']);
        $this->mock(PasswordResetStore::class, fn ($m) => $m->shouldReceive('issueToken')->once()->andThrow(new RuntimeException('outbox down')));
        $failed = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.140'])->postJson('/api/v1/auth/password/forgot', ['email' => $user->email], ['Accept-Language' => 'en'])->assertStatus(202);
        $this->assertSame(__('identity.password_reset_requested', [], 'en'), $failed->json('message'));

        $this->mock(PasswordResetStore::class, fn ($m) => $m->shouldReceive('consumeAndReset')->once()->andReturn((int) $user->id));
        $this->mock(SessionAuthenticator::class, fn ($m) => $m->shouldReceive('destroyAll')->once()->andThrow(new RuntimeException('session db down')));
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.141'])->postJson('/api/v1/auth/password/reset', ['email' => $user->email, 'token' => str_repeat('b', 64), 'password' => 'SafeReset999!'])->assertOk();
    }
}
