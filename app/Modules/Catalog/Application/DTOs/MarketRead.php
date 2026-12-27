<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\DTOs;

final readonly class MarketRead
{
    public function __construct(
        public string $code,
        public string $nameAr,
        public string $nameEn,
        public string $currencyCode,
        public string $defaultTimezone,
        public bool $waitlistOnly,
    ) {}

    public function localizedName(string $locale): string
    {
        return $locale === 'en' ? $this->nameEn : $this->nameAr;
    }
}
