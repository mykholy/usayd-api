<?php

declare(strict_types=1);

namespace Tests\Feature\Catalog;

use App\Modules\Catalog\Application\Ports\CatalogReader;
use App\Modules\Catalog\Infrastructure\Models\Market;
use App\Modules\Catalog\Infrastructure\Models\PricingPlan;
use App\Modules\Catalog\Infrastructure\Models\Program;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class CatalogSchemaAndReaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_reader_returns_only_active_markets_plans_and_published_programs(): void
    {
        Market::query()->create(['code' => 'EG', 'name_ar' => 'مصر', 'name_en' => 'Egypt', 'currency_code' => 'EGP', 'is_active' => true, 'default_timezone' => 'Africa/Cairo', 'waitlist_only' => true]);
        Market::query()->create(['code' => 'AE', 'name_ar' => 'الإمارات', 'name_en' => 'UAE', 'currency_code' => 'AED', 'is_active' => false, 'default_timezone' => 'Asia/Dubai', 'waitlist_only' => true]);

        $pub = Program::query()->create(['slug' => 'quran-1', 'title_ar' => 'قرآن', 'title_en' => 'Quran', 'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Desc', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => true, 'sort_order' => 1]);
        Program::query()->create(['slug' => 'draft-1', 'title_ar' => 'مسودة', 'title_en' => 'Draft', 'summary_ar' => 'ملخص', 'summary_en' => 'Summary', 'description_ar' => 'وصف', 'description_en' => 'Desc', 'level' => 'beginner', 'audience' => 'adult', 'duration_minutes' => 45, 'is_published' => false, 'sort_order' => 0]);

        PricingPlan::query()->create(['market_code' => 'EG', 'program_id' => $pub->id, 'code' => 'eg-8', 'name_ar' => 'خطة', 'name_en' => 'Plan', 'currency_code' => 'EGP', 'unit_amount_minor' => 120000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);
        PricingPlan::query()->create(['market_code' => 'AE', 'program_id' => $pub->id, 'code' => 'ae-8', 'name_ar' => 'مخفي', 'name_en' => 'Hidden', 'currency_code' => 'AED', 'unit_amount_minor' => 30000, 'fraction_digits' => 2, 'lessons_per_month' => 8, 'billing_period' => 'monthly', 'is_active' => true]);

        $reader = $this->app->make(CatalogReader::class);

        $this->assertSame(['EG'], array_map(fn ($m) => $m->code, $reader->activeMarkets()));
        $this->assertSame(['eg-8'], array_map(fn ($p) => $p->code, $reader->activePricingPlans(null, null)));
        $this->assertSame(['quran-1'], array_map(fn ($p) => $p->slug, $reader->publishedPrograms(1, 20, null, null)->items));
        $this->assertNull($reader->findPublishedProgram('draft-1'));
        $this->assertSame('quran-1', $reader->findPublishedProgram((string) $pub->id)?->slug);
    }

    public function test_catalog_migrations_rollback_and_rerun_cleanly(): void
    {
        Artisan::call('migrate:rollback', ['--step' => 3, '--force' => true]);
        $this->assertFalse(Schema::hasTable('pricing_plans') || Schema::hasTable('programs') || Schema::hasTable('markets'));
        Artisan::call('migrate', ['--force' => true]);
        $this->assertTrue(Schema::hasTable('markets') && Schema::hasTable('programs') && Schema::hasTable('pricing_plans'));
    }
}
