<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\DTOs;

final readonly class PricingPlanRead
{
    public function __construct(
        public string $code,
        public string $marketCode,
        public ?string $programSlug,
        public string $nameAr,
        public string $nameEn,
        public string $currencyCode,
        public int $unitAmountMinor,
        public int $fractionDigits,
        public int $lessonsPerMonth,
        public string $billingPeriod,
    ) {}

    public function localizedName(string $locale): string
    {
        return $locale === 'en' ? $this->nameEn : $this->nameAr;
    }
}
