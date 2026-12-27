<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Ports;

use App\Modules\Catalog\Application\DTOs\MarketRead;
use App\Modules\Catalog\Application\DTOs\PaginatedPrograms;
use App\Modules\Catalog\Application\DTOs\PricingPlanRead;
use App\Modules\Catalog\Application\DTOs\ProgramDetailRead;

interface CatalogReader
{
    /**
     * Return all active markets ordered by ISO code.
     *
     * @return list<MarketRead>
     */
    public function activeMarkets(): array;

    /**
     * Return active pricing plans belonging to active markets.
     *
     * @return list<PricingPlanRead>
     */
    public function activePricingPlans(?string $marketCode, ?string $programSlug): array;

    /**
     * Return a bounded page of published programs.
     */
    public function publishedPrograms(int $page, int $perPage, ?string $level, ?string $search): PaginatedPrograms;

    /**
     * Find a published program by numeric ID or slug, including active pricing plans in active markets.
     */
    public function findPublishedProgram(string $identifier): ?ProgramDetailRead;
}
