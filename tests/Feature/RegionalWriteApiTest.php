<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RegionalWriteApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_locale_and_timezone_are_independent_and_own_account_only(): void
    {
        $user = User::factory()->create(['locale' => 'ar', 'country' => 'EG', 'timezone' => 'Africa/Cairo', 'status' => 'active']);
        $other = User::factory()->create(['locale' => 'ar', 'country' => 'SA', 'timezone' => 'Asia/Riyadh', 'status' => 'active']);
        $token = $user->createToken('preferences-test', ['access-api'])->plainTextToken;
        $this->withToken($token)->patchJson('/api/v1/me/preferences', ['locale' => 'en'], ['Idempotency-Key' => 'locale-first-01'])
            ->assertOk()->assertExactJson(['data' => ['locale' => 'en', 'country_selected' => 'EG', 'timezone_id' => 'Africa/Cairo']]);
        $this->patchJson('/api/v1/me/preferences', ['timezone_id' => 'Asia/Riyadh'], ['Idempotency-Key' => 'timezone-next-01'])
            ->assertOk()->assertJsonPath('data.locale', 'en')->assertJsonPath('data.timezone_id', 'Asia/Riyadh');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'en', 'timezone' => 'Asia/Riyadh']);
        // Feature tests reuse the application; a new HTTP request resolves a fresh guard.
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/me/preferences')->assertOk()->assertJsonPath('data.timezone_id', 'Asia/Riyadh');
        $this->assertDatabaseHas('users', ['id' => $other->id, 'locale' => 'ar', 'country' => 'SA', 'timezone' => 'Asia/Riyadh']);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'en', 'country' => 'EG', 'timezone' => 'Asia/Riyadh']);
    }

    public function test_idempotency_replays_same_payload_and_rejects_changed_payload(): void
    {
        $user = User::factory()->create(['locale' => 'ar', 'country' => 'EG', 'timezone' => 'Africa/Cairo', 'status' => 'active']);
        $token = $user->createToken('preferences-test', ['access-api'])->plainTextToken;
        $headers = ['Idempotency-Key' => 'regional-replay-01'];
        $this->withToken($token)->patchJson('/api/v1/me/preferences', ['locale' => 'en'], $headers)->assertOk();
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'en'], $headers)
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'ar'], $headers)
            ->assertUnprocessable()->assertJsonPath('code', 'IDEMPOTENCY_PAYLOAD_MISMATCH');
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'en']);
    }

    public function test_rejects_missing_authentication_and_unsupported_mutations(): void
    {
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'en'])->assertUnauthorized();
        $user = User::factory()->create(['locale' => 'ar', 'country' => 'EG', 'timezone' => 'Africa/Cairo', 'status' => 'active']);
        $token = $user->createToken('preferences-test', ['access-api'])->plainTextToken;
        $this->withToken($token)->patchJson('/api/v1/me/preferences', ['locale' => 'en'])->assertUnprocessable();
        $this->patchJson('/api/v1/me/preferences', ['locale' => 'en'], ['Idempotency-Key' => 'short'])->assertUnprocessable();
        foreach ([[], ['locale' => 'fr'], ['timezone_id' => 'Invalid/Zone'], ['country_selected' => 'SA'], ['locale' => 'en', 'user_id' => 99], ['locale' => null]] as $index => $body) {
            $this->patchJson('/api/v1/me/preferences', $body, ['Idempotency-Key' => 'invalid-body-'.$index])->assertUnprocessable();
        }
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'ar', 'country' => 'EG', 'timezone' => 'Africa/Cairo']);
    }
}
