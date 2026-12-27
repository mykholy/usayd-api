<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Resources;

use App\Modules\Catalog\Application\DTOs\MarketRead;
use App\Modules\Catalog\Application\DTOs\PricingPlanRead;
use App\Modules\Catalog\Application\DTOs\ProgramDetailRead;
use App\Modules\Catalog\Application\DTOs\ProgramSummaryRead;

final class CatalogResource
{
    /** @return array<string, mixed> */
    public static function market(MarketRead $m, string $locale): array
    {
        return ['code' => $m->code, 'name' => $m->localizedName($locale), 'name_ar' => $m->nameAr, 'name_en' => $m->nameEn, 'currency_code' => $m->currencyCode, 'default_timezone' => $m->defaultTimezone, 'waitlist_only' => $m->waitlistOnly];
    }

    /** @return array<string, mixed> */
    public static function pricingPlan(PricingPlanRead $p, string $locale): array
    {
        return ['code' => $p->code, 'market_code' => $p->marketCode, 'program_slug' => $p->programSlug, 'name' => $p->localizedName($locale), 'currency_code' => $p->currencyCode, 'unit_amount_minor' => $p->unitAmountMinor, 'fraction_digits' => $p->fractionDigits, 'lessons_per_month' => $p->lessonsPerMonth, 'billing_period' => $p->billingPeriod];
    }

    /** @return array<string, mixed> */
    public static function programSummary(ProgramSummaryRead $p, string $locale): array
    {
        return ['id' => $p->id, 'slug' => $p->slug, 'title' => $p->localizedTitle($locale), 'summary' => $p->localizedSummary($locale), 'level' => $p->level, 'audience' => $p->audience, 'duration_minutes' => $p->durationMinutes];
    }

    /** @return array<string, mixed> */
    public static function programDetail(ProgramDetailRead $p, string $locale): array
    {
        return self::programSummary(new ProgramSummaryRead($p->id, $p->slug, $p->titleAr, $p->titleEn, $p->summaryAr, $p->summaryEn, $p->level, $p->audience, $p->durationMinutes), $locale) + [
            'description' => $p->localizedDescription($locale),
            'pricing_plans' => array_map(fn (PricingPlanRead $pl): array => self::pricingPlan($pl, $locale), $p->pricingPlans),
        ];
    }
}
