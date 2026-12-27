<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Infrastructure\Providers;

use App\Modules\Catalog\Application\Ports\CatalogReader;
use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Catalog\Infrastructure\Persistence\EloquentCatalogReader;
use Illuminate\Support\ServiceProvider;

final class CatalogServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CatalogReader::class, EloquentCatalogReader::class);
        $this->app->bind(PricingPlanQuoteReader::class, EloquentCatalogReader::class);
    }
}
