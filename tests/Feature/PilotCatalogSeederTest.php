<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Database\Seeders\PilotCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

final class PilotCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_command_and_seeder_are_idempotent_and_non_destructive(): void
    {
        $this->artisan('usayd:seed-pilot-catalog')->assertExitCode(0);

        $this->assertSame(1, Market::query()->count());
        $this->assertSame(3, Program::query()->count());
        $this->assertSame(3, PricingPlan::query()->count());

        $market = Market::query()->where('code', 'EG')->firstOrFail();
        $this->assertTrue($market->is_active);
        $this->assertTrue($market->waitlist_only);
        $this->assertSame('EGP', $market->currency_code);
        $this->assertSame('Africa/Cairo', $market->default_timezone);

        $slugs = Program::query()->orderBy('sort_order')->pluck('slug')->all();
        $this->assertSame(['quran-memorization', 'tajweed', 'arabic'], $slugs);
        $this->assertSame(3, Program::query()->where('is_published', true)->where('audience', 'adult')->count());

        $planCodes = PricingPlan::query()->orderBy('code')->pluck('code')->all();
        $this->assertSame(['eg-arabic-monthly', 'eg-quran-monthly', 'eg-tajweed-monthly'], $planCodes);

        // Customize an existing row to prove re-running never overwrites operator edits.
        $quranPlan = PricingPlan::query()->where('code', 'eg-quran-monthly')->firstOrFail();
        $quranPlan->update(['unit_amount_minor' => 150000]);

        $this->seed(PilotCatalogSeeder::class);
        $this->artisan('usayd:seed-pilot-catalog')->assertExitCode(0);

        $this->assertSame(1, Market::query()->count());
        $this->assertSame(3, Program::query()->count());
        $this->assertSame(3, PricingPlan::query()->count());
        $this->assertSame(150000, $quranPlan->fresh()->unit_amount_minor);
    }

    public function test_seeded_plan_supports_non_charging_quote_with_checkout_disabled(): void
    {
        $this->seed(PilotCatalogSeeder::class);

        $user = User::factory()->create();
        Sanctum::actingAs($user, ['access-api']);

        $response = $this->postJson('/api/v1/me/checkout-quotes', [
            'plan_code' => 'eg-quran-monthly',
            'market_code' => 'EG',
        ]);

        $response->assertOk()
            ->assertJsonPath('data.plan_code', 'eg-quran-monthly')
            ->assertJsonPath('data.market_code', 'EG')
            ->assertJsonPath('data.currency_code', 'EGP')
            ->assertJsonPath('data.checkout_enabled', false);
    }
}
