<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Application\Queries;

use App\Modules\Catalog\Application\DTOs\MarketRead;
use App\Modules\Catalog\Application\Ports\CatalogReader;

final readonly class ListActiveMarkets
{
    public function __construct(private CatalogReader $reader) {}

    /**
     * @return list<MarketRead>
     */
    public function execute(): array
    {
        return $this->reader->activeMarkets();
    }
}
