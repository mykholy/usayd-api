<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\DTOs;

final readonly class ProgramDetailRead
{
    /**
     * @param  list<PricingPlanRead>  $pricingPlans
     */
    public function __construct(
        public int $id,
        public string $slug,
        public string $titleAr,
        public string $titleEn,
        public string $summaryAr,
        public string $summaryEn,
        public string $descriptionAr,
        public string $descriptionEn,
        public string $level,
        public string $audience,
        public int $durationMinutes,
        public array $pricingPlans,
    ) {}

    public function localizedTitle(string $locale): string
    {
        return $locale === 'en' ? $this->titleEn : $this->titleAr;
    }

    public function localizedSummary(string $locale): string
    {
        return $locale === 'en' ? $this->summaryEn : $this->summaryAr;
    }

    public function localizedDescription(string $locale): string
    {
        return $locale === 'en' ? $this->descriptionEn : $this->descriptionAr;
    }
}
