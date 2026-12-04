<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Identity\Application\Queries\ListTimezones;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class RegionalReadApiTest extends TestCase
{
    use RefreshDatabase;

    public function test_preferences_require_authentication_and_are_scoped_to_current_account(): void
    {
        $this->getJson('/api/v1/me/preferences')->assertUnauthorized();
        $user = User::factory()->create(['locale' => 'en', 'country' => 'EG', 'timezone' => 'Asia/Riyadh', 'status' => 'active']);
        $other = User::factory()->create(['locale' => 'ar', 'country' => 'SA', 'timezone' => 'Africa/Cairo', 'status' => 'active']);
        $token = $user->createToken('regional-test', ['access-api'])->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/me/preferences?user_id='.$other->id)->assertOk()->assertExactJson([
            'data' => ['locale' => 'en', 'country_selected' => 'EG', 'timezone_id' => 'Asia/Riyadh'],
        ]);
        $this->assertDatabaseHas('users', ['id' => $user->id, 'locale' => 'en', 'country' => 'EG', 'timezone' => 'Asia/Riyadh']);
    }

    public function test_public_search_and_filter_are_read_only_and_bounded(): void
    {
        $this->getJson('/api/v1/public/timezones?country=EG')->assertOk()
            ->assertJsonPath('data.0.id', 'Africa/Cairo')
            ->assertJsonPath('data.0.city_label_ar', 'القاهرة');
        $this->getJson('/api/v1/public/timezones?q=Riyadh')->assertOk()->assertJsonPath('data.0.id', 'Asia/Riyadh');
        $this->getJson('/api/v1/public/timezones?search='.urlencode('القاهرة'))->assertOk()->assertJsonPath('data.0.id', 'Africa/Cairo');
        $this->getJson('/api/v1/public/timezones?search=not-a-zone')->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/v1/public/timezones?country=egypt')->assertUnprocessable();
        $this->getJson('/api/v1/public/timezones?q=a&search=b')->assertUnprocessable();
        $this->getJson('/api/v1/public/timezones?q='.str_repeat('a', 101))->assertUnprocessable();
        $this->getJson('/api/v1/public/timezones?q[]=a')->assertUnprocessable();
    }

    public function test_timezone_offsets_use_the_supplied_instant_and_dst(): void
    {
        $query = new ListTimezones;
        $winter = $query->execute('America/New_York', null, new DateTimeImmutable('2026-01-01T12:00:00Z'));
        $summer = $query->execute('America/New_York', null, new DateTimeImmutable('2026-07-01T12:00:00Z'));
        $this->assertSame('-05:00', $winter[0]['utc_offset_now']);
        $this->assertSame('-04:00', $summer[0]['utc_offset_now']);
    }
}
