<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class PublicCatalogApiTest extends TestCase
{
    use RefreshDatabase;

    private function makeMarket(string $code, string $ar, string $en, string $currency, string $tz, bool $active = true, bool $waitlist = true): Market
    {
        return Market::query()->create(['code' => $code, 'name_ar' => $ar, 'name_en' => $en, 'currency_code' => $currency, 'is_active' => $active, 'default_timezone' => $tz, 'waitlist_only' => $waitlist]);
    }

    private function makeProgram(string $slug, string $ar, string $en, string $level = 'beginner', bool $published = true, int $sort = 1): Program
    {
        return Program::query()->create(['slug' => $slug, 'title_ar' => $ar, 'title_en' => $en, 'summary_ar' => "ملخص {$ar}", 'summary_en' => "Summary {$en}", 'description_ar' => "وصف {$ar}", 'description_en' => "Desc {$en}", 'level' => $level, 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => $published, 'sort_order' => $sort]);
    }

    private function makePlan(string $code, string $market, ?int $programId, string $currency, int $minor, int $digits = 2, bool $active = true): PricingPlan
    {
        return PricingPlan::query()->create(['market_code' => $market, 'program_id' => $programId, 'code' => $code, 'name_ar' => "خطة {$code}", 'name_en' => "Plan {$code}", 'currency_code' => $currency, 'unit_amount_minor' => $minor, 'fraction_digits' => $digits, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => $active]);
    }

    public function test_markets_endpoint_returns_only_active_markets_with_localization(): void
    {
        $this->makeMarket('EG', 'مصر', 'Egypt', 'EGP', 'Africa/Cairo', true, true);
        $this->makeMarket('SA', 'السعودية', 'Saudi Arabia', 'SAR', 'Asia/Riyadh', true, false);
        $this->makeMarket('US', 'أمريكا', 'USA', 'USD', 'America/New_York', false, true);

        $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/public/markets')
            ->assertOk()->assertHeader('Content-Language', 'ar')
            ->assertJsonPath('meta', ['locale' => 'ar', 'count' => 2])
            ->assertJsonPath('data.0.name', 'مصر')->assertJsonPath('data.0.waitlist_only', true)
            ->assertJsonPath('data.1.code', 'SA')->assertJsonMissing(['code' => 'US']);

        $this->withHeader('Accept-Language', 'ar')->getJson('/api/v1/public/markets?locale=en')
            ->assertOk()->assertHeader('Content-Language', 'en')
            ->assertJsonPath('data.0.name', 'Egypt')->assertJsonPath('data.1.name', 'Saudi Arabia');

        $this->getJson('/api/v1/public/markets?locale=fr')
            ->assertUnprocessable()->assertHeader('Content-Type', 'application/problem+json')
            ->assertJsonPath('errorCode', 'VALIDATION_FAILED');
    }

    public function test_pricing_filters_active_markets_plans_and_integer_minor_units(): void
    {
        $this->makeMarket('EG', 'مصر', 'Egypt', 'EGP', 'Africa/Cairo');
        $this->makeMarket('KW', 'الكويت', 'Kuwait', 'KWD', 'Asia/Kuwait');
        $this->makeMarket('AE', 'الإمارات', 'UAE', 'AED', 'Asia/Dubai', false);
        $pub = $this->makeProgram('quran-foundation', 'تأسيس القرآن', 'Quran Foundation');
        $draft = $this->makeProgram('hidden-draft', 'مسودة', 'Draft', 'beginner', false, 2);

        $this->makePlan('eg-quran-8', 'EG', $pub->id, 'EGP', 120000);
        $this->makePlan('kw-quran-8', 'KW', $pub->id, 'KWD', 25000, 3);
        $this->makePlan('eg-inactive', 'EG', $pub->id, 'EGP', 99900, 2, false);
        $this->makePlan('ae-hidden', 'AE', $pub->id, 'AED', 30000);
        $this->makePlan('eg-draft-prog', 'EG', $draft->id, 'EGP', 50000);

        $res = $this->getJson('/api/v1/public/pricing?market=EG&program_slug=quran-foundation&locale=en')
            ->assertOk()->assertHeader('Content-Language', 'en')
            ->assertJsonPath('meta', ['locale' => 'en', 'market' => 'EG', 'count' => 1])
            ->assertJsonPath('data.0.code', 'eg-quran-8')->assertJsonPath('data.0.program_slug', 'quran-foundation');
        $this->assertSame(120000, $res->json('data.0.unit_amount_minor'));
        $this->assertSame(2, $res->json('data.0.fraction_digits'));

        $this->getJson('/api/v1/public/pricing')->assertOk()
            ->assertJsonPath('meta.count', 2)->assertJsonPath('data.1.fraction_digits', 3)
            ->assertJsonMissing(['code' => 'eg-inactive'])->assertJsonMissing(['code' => 'ae-hidden'])->assertJsonMissing(['code' => 'eg-draft-prog']);

        $this->getJson('/api/v1/public/pricing?market=egy')
            ->assertUnprocessable()->assertHeader('Content-Type', 'application/problem+json');
    }

    public function test_programs_list_paginates_filters_and_excludes_unpublished(): void
    {
        $this->makeProgram('prog-1', 'برنامج 1', 'Program 1', 'beginner', true, 1);
        $this->makeProgram('prog-2', 'برنامج 2', 'Program 2', 'beginner', true, 2);
        $this->makeProgram('prog-3', 'برنامج 3', 'Program 3', 'advanced', true, 3);
        $this->makeProgram('secret-draft', 'سري', 'Secret', 'beginner', false, 0);

        $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/programs?per_page=2&page=1')
            ->assertOk()->assertHeader('Content-Language', 'en')
            ->assertJsonPath('meta', ['locale' => 'en', 'total' => 3, 'per_page' => 2, 'current_page' => 1, 'last_page' => 2])
            ->assertJsonCount(2, 'data')->assertJsonMissing(['slug' => 'secret-draft']);

        $this->getJson('/api/v1/programs?level=advanced&locale=ar')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.title', 'برنامج 3');
        $this->getJson('/api/v1/programs?q=Program+2&locale=en')->assertOk()
            ->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.slug', 'prog-2');

        foreach (['per_page=51', 'limit=51', 'page=0'] as $invalid) {
            $this->getJson("/api/v1/programs?{$invalid}")
                ->assertUnprocessable()->assertHeader('Content-Type', 'application/problem+json');
        }
    }

    public function test_program_show_supports_slug_and_id_with_identical_404(): void
    {
        $this->makeMarket('EG', 'مصر', 'Egypt', 'EGP', 'Africa/Cairo');
        $this->makeMarket('JO', 'الأردن', 'Jordan', 'JOD', 'Asia/Amman', false);
        $pub = $this->makeProgram('tajweed-basics', 'أساسيات التجويد', 'Tajweed Basics');
        $draft = $this->makeProgram('unpublished-course', 'غير منشور', 'Unpublished', 'beginner', false, 2);
        $this->makePlan('eg-tajweed-4', 'EG', $pub->id, 'EGP', 80000);
        $this->makePlan('jo-hidden', 'JO', $pub->id, 'JOD', 45000, 3);

        $this->getJson('/api/v1/programs/tajweed-basics?locale=en')->assertOk()
            ->assertHeader('Content-Language', 'en')->assertJsonPath('data.title', 'Tajweed Basics')
            ->assertJsonCount(1, 'data.pricing_plans')->assertJsonPath('data.pricing_plans.0.code', 'eg-tajweed-4');
        $this->withHeader('Accept-Language', 'ar')->getJson("/api/v1/programs/{$pub->id}")->assertOk()
            ->assertJsonPath('data.title', 'أساسيات التجويد');

        $missing = $this->withHeader('Accept-Language', 'en')->getJson('/api/v1/programs/missing')
            ->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');
        $hidden = $this->withHeader('Accept-Language', 'en')->getJson("/api/v1/programs/{$draft->slug}")
            ->assertNotFound()->assertHeader('Content-Type', 'application/problem+json');

        $this->assertSame([$missing->json('type'), $missing->json('title'), $missing->json('detail'), $missing->json('errorCode')],
            [$hidden->json('type'), $hidden->json('title'), $hidden->json('detail'), $hidden->json('errorCode')]);
    }

    public function test_catalog_migrations_rollback_and_rerun_cleanly(): void
    {
        Artisan::call('migrate:rollback', ['--step' => 3, '--force' => true]);
        $this->assertFalse(Schema::hasTable('pricing_plans') || Schema::hasTable('programs') || Schema::hasTable('markets'));
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('markets') && Schema::hasTable('programs') && Schema::hasTable('pricing_plans'));
    }
}
