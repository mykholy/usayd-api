<?php

declare(strict_types=1);

namespace Tests\Feature\Flutter;

use App\Models\User;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

final class FlutterContractParityTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Headers sent by usayd-flutter ApiClient::_buildHeaders().
     *
     * @return array<string, string>
     */
    private function flutterHeaders(?string $token = null, string $locale = 'ar', ?string $idempotencyKey = null): array
    {
        $headers = [
            'Accept' => 'application/json',
            'Accept-Language' => $locale,
            'X-Client-Platform' => 'flutter',
        ];

        if ($token !== null && $token !== '') {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return $headers;
    }

    public function test_flutter_auth_lifecycle_register_login_refresh_profile_and_logout(): void
    {
        // 1. Register with Flutter payload & headers
        $registerResponse = $this->withHeaders($this->flutterHeaders(locale: 'ar'))
            ->postJson('/api/v1/auth/register', [
                'name' => 'أحمد الطالب',
                'email' => 'flutter.learner@example.test',
                'password' => 'SecurePass123!',
                'phone' => '+201012345678',
                'locale' => 'ar',
                'device_name' => 'flutter-mobile',
            ]);

        $registerResponse->assertCreated()
            ->assertJsonStructure([
                'data' => [
                    'access_token',
                    'expires_in',
                    'refresh_token',
                    'token_type',
                ],
            ])
            ->assertJsonPath('data.token_type', 'Bearer');

        $accessToken = (string) $registerResponse->json('data.access_token');
        $refreshToken = (string) $registerResponse->json('data.refresh_token');

        // 2. Fetch profile via /api/v1/auth/me (Flutter ApiClient.getProfile) and /api/v1/me alias
        $authMeResponse = $this->withHeaders($this->flutterHeaders(token: $accessToken, locale: 'ar'))
            ->getJson('/api/v1/auth/me');

        $authMeResponse->assertOk()
            ->assertJsonPath('data.name', 'أحمد الطالب')
            ->assertJsonPath('data.email', 'flutter.learner@example.test')
            ->assertJsonPath('data.phone', '+201012345678')
            ->assertJsonPath('data.locale', 'ar')
            ->assertJsonPath('data.country', (string) config('identity.registration_country'))
            ->assertJsonPath('data.timezone', (string) config('identity.registration_timezone'))
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.role', 'learner')
            ->assertJsonPath('data.roles', ['learner'])
            ->assertJsonPath('data.is_minor', false)
            ->assertJsonPath('data.verification_status', 'pending');

        $meResponse = $this->withHeaders($this->flutterHeaders(token: $accessToken, locale: 'ar'))
            ->getJson('/api/v1/me');

        $meResponse->assertOk();
        $this->assertSame($authMeResponse->json('data'), $meResponse->json('data'));

        // 3. Rotate refresh token
        $refreshResponse = $this->withHeaders($this->flutterHeaders(locale: 'en'))
            ->postJson('/api/v1/auth/refresh', [
                'refresh_token' => $refreshToken,
                'device_name' => 'flutter-mobile',
            ]);

        $refreshResponse->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'access_token',
                    'expires_in',
                    'refresh_token',
                    'token_type',
                ],
            ]);

        $rotatedAccess = (string) $refreshResponse->json('data.access_token');
        $this->assertNotSame($accessToken, $rotatedAccess);

        // 4. Replaying old refresh token must fail closed with 401/403 RFC 7807
        $replayResponse = $this->withHeaders($this->flutterHeaders(locale: 'en'))
            ->postJson('/api/v1/auth/refresh', [
                'refresh_token' => $refreshToken,
                'device_name' => 'flutter-mobile',
            ]);

        $this->assertContains($replayResponse->status(), [401, 403]);
        $replayResponse->assertHeader('Content-Type', 'application/problem+json');

        // 5. Logout revokes token cleanly
        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->flutterHeaders(token: $rotatedAccess, locale: 'ar'))
            ->postJson('/api/v1/auth/logout', ['all_devices' => false])
            ->assertOk();

        $this->app['auth']->forgetGuards();
        $this->withHeaders($this->flutterHeaders(token: $rotatedAccess, locale: 'ar'))
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_profile_exposes_accurate_role_status_country_phone_and_adult_only_minor_flag(): void
    {
        $teacher = User::factory()->create([
            'name' => 'Sheikh Teacher',
            'email' => 'teacher.flutter@example.test',
            'phone' => '+966501234567',
            'locale' => 'en',
            'country' => 'SA',
            'timezone' => 'Asia/Riyadh',
            'status' => 'active',
            'role' => 'teacher',
            'password' => Hash::make('TeacherPass123!'),
        ]);

        $login = $this->withHeaders($this->flutterHeaders(locale: 'en'))
            ->postJson('/api/v1/auth/login', [
                'email' => $teacher->email,
                'password' => 'TeacherPass123!',
                'device_name' => 'flutter-ios',
            ])
            ->assertOk();

        $token = (string) $login->json('data.access_token');

        $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en'))
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('data.id', (string) $teacher->id)
            ->assertJsonPath('data.phone', '+966501234567')
            ->assertJsonPath('data.country', 'SA')
            ->assertJsonPath('data.timezone', 'Asia/Riyadh')
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.role', 'teacher')
            ->assertJsonPath('data.roles', ['teacher'])
            ->assertJsonPath('data.is_minor', false)
            ->assertJsonPath('data.verification_status', 'verified');
    }

    public function test_suspended_user_and_unauthenticated_requests_fail_closed(): void
    {
        $this->withHeaders($this->flutterHeaders(locale: 'ar'))
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'UNAUTHORIZED');

        $suspended = User::factory()->create([
            'status' => 'suspended',
            'role' => 'learner',
        ]);
        $token = $suspended->createToken('flutter-mobile', ['access-api'])->plainTextToken;

        $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en'))
            ->getJson('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_rate_limited_problem_details_includes_both_retry_after_and_camel_case_keys_in_ar_and_en(): void
    {
        foreach (['ar', 'en'] as $locale) {
            $response = $this->withHeaders($this->flutterHeaders(locale: $locale))
                ->getJson('/api/v1/test/errors/rate-limited');

            $response->assertStatus(429)
                ->assertHeader('Content-Type', 'application/problem+json')
                ->assertHeader('Content-Language', $locale)
                ->assertHeader('Retry-After', '120')
                ->assertJsonPath('status', 429)
                ->assertJsonPath('code', 'RATE_LIMITED')
                ->assertJsonPath('retryAfter', 120)
                ->assertJsonPath('retry_after', 120);
        }
    }

    public function test_flutter_offline_queue_preferences_mutation_respects_idempotency_and_locale_independence(): void
    {
        $learner = User::factory()->create([
            'locale' => 'ar',
            'country' => 'EG',
            'timezone' => 'Africa/Cairo',
            'status' => 'active',
            'role' => 'learner',
        ]);
        $token = $learner->createToken('flutter-mobile', ['access-api'])->plainTextToken;

        // Missing Idempotency-Key fails validation (422)
        $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en'))
            ->patchJson('/api/v1/me/preferences', ['locale' => 'en'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json');

        // Updating locale with Idempotency-Key preserves country and timezone independently
        $idemKey = 'flutter-pref-update-001';
        $first = $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en', idempotencyKey: $idemKey))
            ->patchJson('/api/v1/me/preferences', ['locale' => 'en'])
            ->assertOk()
            ->assertJsonPath('data.locale', 'en')
            ->assertJsonPath('data.country_selected', 'EG')
            ->assertJsonPath('data.timezone_id', 'Africa/Cairo');

        // Exact replay returns cached 200 without duplicating mutation
        $replay = $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en', idempotencyKey: $idemKey))
            ->patchJson('/api/v1/me/preferences', ['locale' => 'en'])
            ->assertOk();
        $this->assertEquals($first->json('data'), $replay->json('data'));

        // Reusing Idempotency-Key with different payload returns 422 IDEMPOTENCY_PAYLOAD_MISMATCH
        $this->withHeaders($this->flutterHeaders(token: $token, locale: 'en', idempotencyKey: $idemKey))
            ->patchJson('/api/v1/me/preferences', ['timezone_id' => 'Asia/Riyadh'])
            ->assertUnprocessable()
            ->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');
    }

    public function test_flutter_bearer_classroom_join_enforces_participant_isolation_and_recording_off(): void
    {
        $program = Program::query()->create([
            'slug' => 'flutter-hifz',
            'title_ar' => 'برنامج الحفظ',
            'title_en' => 'Hifz Program',
            'summary_ar' => 'ملخص',
            'summary_en' => 'Summary',
            'description_ar' => 'وصف',
            'description_en' => 'Description',
            'level' => 'beginner',
            'audience' => 'adult',
            'duration_minutes' => 45,
            'is_published' => true,
        ]);

        $teacher = User::factory()->create(['role' => 'teacher', 'status' => 'active']);
        $learner = User::factory()->create(['role' => 'learner', 'status' => 'active']);
        $stranger = User::factory()->create(['role' => 'learner', 'status' => 'active']);

        $startsAt = now()->utc()->addMinutes(5);
        $endsAt = $startsAt->copy()->addMinutes(45);

        $slot = AvailabilitySlot::query()->create([
            'teacher_id' => $teacher->id,
            'program_id' => $program->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => 'booked',
        ]);

        $booking = Booking::query()->create([
            'learner_id' => $learner->id,
            'teacher_id' => $teacher->id,
            'program_id' => $program->id,
            'slot_id' => $slot->id,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => 'confirmed',
        ]);

        $strangerToken = $stranger->createToken('flutter-mobile', ['access-api'])->plainTextToken;
        $this->withHeaders($this->flutterHeaders(token: $strangerToken, locale: 'ar'))
            ->postJson("/api/v1/lessons/{$booking->id}/join")
            ->assertForbidden()
            ->assertHeader('Content-Type', 'application/problem+json');

        $this->app['auth']->forgetGuards();
        $learnerToken = $learner->createToken('flutter-mobile', ['access-api'])->plainTextToken;
        $this->withHeaders($this->flutterHeaders(token: $learnerToken, locale: 'ar'))
            ->postJson("/api/v1/lessons/{$booking->id}/join")
            ->assertOk()
            ->assertJsonPath('data.booking_id', $booking->id)
            ->assertJsonPath('data.can_join', true)
            ->assertJsonPath('data.recording_enabled', false);
    }
}
