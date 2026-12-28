<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\InAppNotification;
use App\Models\LearningPlan;
use App\Models\User;
use App\Services\Auth\TokenService;
use App\Support\Http\ProblemDetailsResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

final class IamHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('login:ip:127.0.0.1');
        RateLimiter::clear('login:ip:203.0.113.10');
    }

    public function test_email_is_normalized_for_registration_and_login(): void
    {
        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'Normalized User',
            'email' => '  Mixed.Case@Example.TEST  ',
            'password' => 'StrongPass123!',
            'locale' => 'en',
        ], ['Accept-Language' => 'en']);

        $response->assertCreated();
        $this->assertDatabaseHas('users', ['email' => 'mixed.case@example.test']);

        $duplicate = $this->postJson('/api/v1/auth/register', [
            'name' => 'Duplicate User',
            'email' => 'MIXED.CASE@EXAMPLE.TEST',
            'password' => 'StrongPass123!',
        ], ['Accept-Language' => 'ar']);

        $duplicate->assertUnprocessable()
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.email.0', 'قيمة حقل البريد الإلكتروني مستخدمة بالفعل.');

        $this->postJson('/api/v1/auth/login', [
            'email' => '  MIXED.CASE@example.test ',
            'password' => 'StrongPass123!',
        ])->assertOk()->assertJsonStructure(['data' => ['access_token', 'refresh_token']]);
    }

    public function test_per_ip_login_spray_is_throttled_and_valid_login_does_not_reset_ip_counter(): void
    {
        $validUser = User::factory()->create([
            'email' => 'valid-spray@example.test',
            'password' => Hash::make('ValidPass123!'),
            'status' => 'active',
        ]);

        // 19 failed logins against distinct emails from one IP.
        for ($i = 1; $i <= 19; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
                ->postJson('/api/v1/auth/login', [
                    'email' => "spray-{$i}@example.test",
                    'password' => 'WrongPassword123!',
                ])->assertUnauthorized();
        }

        // A valid login from the same IP succeeds, but must NOT clear the IP spray counter.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'email' => $validUser->email,
                'password' => 'ValidPass123!',
            ])->assertOk();

        // 20th failed attempt hits the per-IP threshold.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'spray-20@example.test',
                'password' => 'WrongPassword123!',
            ])->assertUnauthorized();

        // 21st attempt from that IP must be rejected with 429 + Retry-After + retryAfter.
        $throttled = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
            ->postJson('/api/v1/auth/login', [
                'email' => 'spray-21@example.test',
                'password' => 'WrongPassword123!',
            ], ['Accept-Language' => 'en']);

        $throttled->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertGreaterThanOrEqual(1, (int) $throttled->json('retryAfter'));

        // Different IP is unaffected.
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.20'])
            ->postJson('/api/v1/auth/login', [
                'email' => $validUser->email,
                'password' => 'ValidPass123!',
            ])->assertOk();
    }

    public function test_register_endpoint_is_rate_limited_with_problem_details_and_retry_after(): void
    {
        $ip = '198.51.100.10';
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/auth/register', [
                    'name' => 'Rate Test',
                    'email' => 'invalid-email',
                    'password' => 'short',
                ])->assertUnprocessable();
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/register', [
                'name' => 'Rate Test',
                'email' => 'rate11@example.test',
                'password' => 'StrongPass123!',
            ], ['Accept-Language' => 'ar']);

        $response->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertStringContainsString('application/problem+json', (string) $response->headers->get('Content-Type'));
        $this->assertIsInt($response->json('retryAfter'));
        $this->assertGreaterThanOrEqual(1, $response->json('retryAfter'));
    }

    public function test_refresh_endpoint_is_rate_limited_with_problem_details_and_retry_after(): void
    {
        $ip = '198.51.100.20';
        for ($i = 1; $i <= 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => $ip])
                ->postJson('/api/v1/auth/refresh', [
                    'refresh_token' => '0|invalid-token-'.$i,
                ])->assertUnauthorized();
        }

        $response = $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/api/v1/auth/refresh', [
                'refresh_token' => '0|invalid-token-31',
            ], ['Accept-Language' => 'en']);

        $response->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('code', 'RATE_LIMITED');
        $this->assertIsInt($response->json('retryAfter'));
        $this->assertGreaterThanOrEqual(1, $response->json('retryAfter'));
    }

    public function test_logout_rejects_invalid_all_devices_value_with_localized_422(): void
    {
        $user = User::factory()->create(['status' => 'active']);
        $tokens = app(TokenService::class)->issueTokens($user);

        $this->withToken($tokens['access_token'])
            ->postJson('/api/v1/auth/logout', ['all_devices' => 'not-a-boolean'], ['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('code', 'VALIDATION_FAILED')
            ->assertJsonPath('errors.all_devices.0', 'يجب أن يكون حقل جميع الأجهزة صحيحا أو خطأ.');

        $this->withToken($tokens['access_token'])
            ->postJson('/api/v1/auth/logout', ['all_devices' => 'not-a-boolean'], ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.all_devices.0', 'The all devices field must be true or false.');
    }

    public function test_logout_all_devices_revokes_all_database_sessions_for_owner_only(): void
    {
        config(['session.driver' => 'database']);

        $user = User::factory()->create(['status' => 'active']);
        $other = User::factory()->create(['status' => 'active']);
        $tokens = app(TokenService::class)->issueTokens($user, 'mobile-app');

        DB::table('sessions')->insert([
            ['id' => 'sess-user-1', 'user_id' => $user->id, 'payload' => 'a', 'last_activity' => time()],
            ['id' => 'sess-user-2', 'user_id' => $user->id, 'payload' => 'b', 'last_activity' => time()],
            ['id' => 'sess-other-1', 'user_id' => $other->id, 'payload' => 'c', 'last_activity' => time()],
        ]);

        $this->withToken($tokens['access_token'])
            ->postJson('/api/v1/auth/logout', ['all_devices' => true])
            ->assertOk();

        $this->assertDatabaseMissing('sessions', ['id' => 'sess-user-1']);
        $this->assertDatabaseMissing('sessions', ['id' => 'sess-user-2']);
        $this->assertDatabaseHas('sessions', ['id' => 'sess-other-1', 'user_id' => $other->id]);
    }

    public function test_stateful_spa_login_regenerates_session_and_logout_invalidates_and_rotates_csrf(): void
    {
        $user = User::factory()->create([
            'email' => 'spa@example.test',
            'password' => Hash::make('SpaPassword123!'),
            'status' => 'active',
        ]);

        $headers = [
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/login',
            'Accept' => 'application/json',
        ];

        $this->withHeaders($headers)->get('/sanctum/csrf-cookie')->assertSuccessful();
        $sessionIdBeforeLogin = $this->app['session.store']->getId();

        $loginResponse = $this->withHeaders($headers)->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SpaPassword123!',
        ]);

        $loginResponse->assertOk()
            ->assertJsonPath('data.session_authenticated', true)
            ->assertJsonPath('data.user.email', $user->email);

        $sessionIdAfterLogin = $this->app['session.store']->getId();
        $this->assertNotSame($sessionIdBeforeLogin, $sessionIdAfterLogin);

        $this->withHeaders($headers)->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.id', (string) $user->id);

        $csrfBeforeLogout = $this->app['session.store']->token();
        $this->withHeaders($headers)->postJson('/api/v1/auth/logout')->assertOk();

        $csrfAfterLogout = $this->app['session.store']->token();
        $this->assertNotSame($sessionIdAfterLogin, $this->app['session.store']->getId());
        $this->assertIsString($csrfAfterLogout);
        $this->assertNotSame('', $csrfAfterLogout);
        $this->assertNotSame($csrfBeforeLogout, $csrfAfterLogout);

        $this->app['auth']->forgetGuards();
        $this->withHeaders($headers)->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_suspended_user_stateful_session_is_invalidated_on_next_protected_request(): void
    {
        $user = User::factory()->create([
            'email' => 'suspend-spa@example.test',
            'password' => Hash::make('SpaPassword123!'),
            'status' => 'active',
        ]);

        $headers = [
            'Origin' => 'http://localhost:3000',
            'Referer' => 'http://localhost:3000/login',
            'Accept' => 'application/json',
        ];

        $this->withHeaders($headers)->get('/sanctum/csrf-cookie')->assertSuccessful();
        $this->withHeaders($headers)->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SpaPassword123!',
        ])->assertOk();

        $sessionIdWhileActive = $this->app['session.store']->getId();
        $user->update(['status' => 'suspended']);
        $this->app['auth']->forgetGuards();

        $this->withHeaders($headers)->getJson('/api/v1/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'UNAUTHORIZED');

        $this->assertNotSame($sessionIdWhileActive, $this->app['session.store']->getId());
        $this->assertFalse($this->app['auth']->guard('web')->check());
    }

    public function test_csrf_mismatch_419_renders_localized_problem_details_not_internal_error(): void
    {
        $arRequest = Request::create('/api/v1/auth/logout', 'POST', server: ['HTTP_ACCEPT_LANGUAGE' => 'ar']);
        $arResponse = ProblemDetailsResponse::fromThrowable(new HttpException(419, 'CSRF token mismatch.', new TokenMismatchException), $arRequest);
        $this->assertSame(419, $arResponse->getStatusCode());
        $this->assertStringContainsString('application/problem+json', (string) $arResponse->headers->get('Content-Type'));
        $this->assertSame('ar', $arResponse->headers->get('Content-Language'));
        $arBody = $arResponse->getData(true);
        $this->assertSame('CSRF_TOKEN_MISMATCH', $arBody['code']);
        $this->assertSame('رمز الحماية غير صالح', $arBody['title']);

        $enRequest = Request::create('/api/v1/auth/logout', 'POST', server: ['HTTP_ACCEPT_LANGUAGE' => 'en']);
        $enResponse = ProblemDetailsResponse::fromThrowable(new HttpException(419, 'CSRF token mismatch.', new TokenMismatchException), $enRequest);
        $this->assertSame(419, $enResponse->getStatusCode());
        $this->assertSame('en', $enResponse->headers->get('Content-Language'));
        $enBody = $enResponse->getData(true);
        $this->assertSame('CSRF_TOKEN_MISMATCH', $enBody['code']);
        $this->assertSame('CSRF Token Mismatch', $enBody['title']);
    }

    public function test_localized_validation_for_preferences_and_timezones_across_consecutive_locales(): void
    {
        $user = User::factory()->create(['status' => 'active', 'locale' => 'ar', 'timezone' => 'Africa/Cairo']);
        $token = $user->createToken('i18n-test', ['access-api'])->plainTextToken;

        $arTz = $this->withToken($token)
            ->patchJson('/api/v1/me/preferences', ['timezone_id' => 'Mars/Olympus'], [
                'Accept-Language' => 'ar',
                'Idempotency-Key' => 'tz-ar-invalid-02',
            ])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'ar');
        $this->assertSame('يجب أن يكون حقل المنطقة الزمنية منطقة زمنية صالحة.', $arTz->json('errors')['preferences.timezone_id'][0]);

        $enTz = $this->withToken($token)
            ->patchJson('/api/v1/me/preferences', ['timezone_id' => 'Mars/Olympus'], [
                'Accept-Language' => 'en',
                'Idempotency-Key' => 'tz-en-invalid-01',
            ])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'en');
        $this->assertSame('The timezone field must be a valid timezone.', $enTz->json('errors')['preferences.timezone_id'][0]);

        $arBadKey = $this->withToken($token)
            ->patchJson('/api/v1/me/preferences', ['locale' => 'en'], [
                'Accept-Language' => 'ar',
                'Idempotency-Key' => 'bad key with spaces',
            ])
            ->assertStatus(400)
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('code', 'IDEMPOTENCY_INVALID_KEY');
        $this->assertSame(__('api.idempotency_invalid_detail', [], 'ar'), $arBadKey->json('detail'));

        $arShortKey = $this->withToken($token)
            ->patchJson('/api/v1/me/preferences', ['locale' => 'en'], [
                'Accept-Language' => 'ar',
                'Idempotency-Key' => 'short',
            ])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'ar');
        $this->assertSame('يجب ألا يقل حقل مفتاح منع التكرار عن 8 أحرف.', $arShortKey->json('errors.idempotency_key.0'));

        $this->getJson('/api/v1/public/timezones?search=cairo&q=cairo&country=eg', ['Accept-Language' => 'ar'])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('errors.search.0', 'وجود حقل نص البحث يمنع إرسال حقل استعلام البحث.')
            ->assertJsonPath('errors.country.0', 'صيغة حقل الدولة غير صالحة.');

        $this->getJson('/api/v1/public/timezones?search=cairo&q=cairo&country=eg', ['Accept-Language' => 'en'])
            ->assertUnprocessable()
            ->assertHeader('Content-Language', 'en')
            ->assertJsonPath('errors.search.0', 'The search field prohibits search query from being present.')
            ->assertJsonPath('errors.country.0', 'The country field format is invalid.');
    }

    public function test_rbac_matrix_and_cross_account_isolation_across_all_roles(): void
    {
        $users = [];
        foreach (UserRole::values() as $role) {
            $users[$role] = User::factory()->create(['role' => $role, 'status' => 'active']);
        }

        $owner = $users['learner'];
        $otherLearner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $otherNotification = InAppNotification::query()->create([
            'user_id' => $otherLearner->id,
            'type' => 'system',
            'title_ar' => 'إشعار',
            'title_en' => 'Notice',
            'body_ar' => 'محتوى',
            'body_en' => 'Body',
        ]);
        $otherPlan = LearningPlan::query()->create([
            'user_id' => $otherLearner->id,
            'title' => 'Other Plan',
            'status' => 'active',
        ]);

        // Unauthenticated requests return 401.
        foreach (['/api/v1/me', '/api/v1/me/preferences', '/api/v1/admin/users', '/api/v1/admin/audit-events', '/api/v1/admin/feature-flags'] as $uri) {
            $this->app['auth']->forgetGuards();
            $this->getJson($uri)->assertUnauthorized();
        }

        // Only admin may access /api/v1/admin/* endpoints.
        foreach (UserRole::values() as $role) {
            $this->app['auth']->forgetGuards();
            $token = $users[$role]->createToken('rbac-'.$role, ['access-api'])->plainTextToken;
            $expected = $role === 'admin' ? 200 : 403;

            $this->withToken($token)->getJson('/api/v1/admin/users')->assertStatus($expected);
            $this->withToken($token)->getJson('/api/v1/admin/audit-events')->assertStatus($expected);
            $this->withToken($token)->getJson('/api/v1/admin/feature-flags')->assertStatus($expected);
        }

        // Admin can filter users by ALL 6 canonical roles.
        $this->app['auth']->forgetGuards();
        $adminToken = $users['admin']->createToken('rbac-admin-filter', ['access-api'])->plainTextToken;
        foreach (UserRole::values() as $role) {
            $response = $this->withToken($adminToken)->getJson('/api/v1/admin/users?role='.$role);
            $response->assertOk();
            $expectedCount = $role === 'learner' ? 2 : 1;
            $this->assertSame($expectedCount, $response->json('meta.total'), "Unexpected count for role {$role}");
        }
        $this->withToken($adminToken)->getJson('/api/v1/admin/users?role=superadmin')->assertUnprocessable();

        // Cross-account denial for notifications and learning plans.
        $this->app['auth']->forgetGuards();
        $ownerToken = $owner->createToken('cross-acct', ['access-api'])->plainTextToken;
        $this->withToken($ownerToken)->postJson("/api/v1/me/notifications/{$otherNotification->id}/read")->assertForbidden();
        $this->withToken($ownerToken)->getJson("/api/v1/learning-plans/{$otherPlan->id}")->assertForbidden();
    }
}
