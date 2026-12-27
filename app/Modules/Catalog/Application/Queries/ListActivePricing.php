<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Application\DTOs\PricingPlanRead;
use App\Modules\Catalog\Application\Ports\CatalogReader;

final readonly class ListActivePricing
{
    public function __construct(private CatalogReader $reader) {}

    /**
     * @return list<PricingPlanRead>
     */
    public function execute(?string $marketCode, ?string $programSlug): array
    {
        return $this->reader->activePricingPlans($marketCode, $programSlug);
    }
}
