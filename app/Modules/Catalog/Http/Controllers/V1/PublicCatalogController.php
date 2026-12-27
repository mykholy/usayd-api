<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Controllers\V1;

use App\Modules\Catalog\Application\DTOs\MarketRead;
use App\Modules\Catalog\Application\DTOs\PricingPlanRead;
use App\Modules\Catalog\Application\Queries\ListActiveMarkets;
use App\Modules\Catalog\Application\Queries\ListActivePricing;
use App\Modules\Catalog\Http\Requests\ListPricingRequest;
use App\Modules\Catalog\Http\Requests\LocaleQueryRequest;
use App\Modules\Catalog\Http\Resources\CatalogResource;
use Illuminate\Http\JsonResponse;

final class PublicCatalogController
{
    public function markets(LocaleQueryRequest $request, ListActiveMarkets $query): JsonResponse
    {
        $locale = $request->resolvedLocale();
        $markets = $query->execute();

        return response()->json([
            'data' => array_map(fn (MarketRead $m): array => CatalogResource::market($m, $locale), $markets),
            'meta' => ['locale' => $locale, 'count' => count($markets)],
        ])->header('Content-Language', $locale);
    }

    public function pricing(ListPricingRequest $request, ListActivePricing $query): JsonResponse
    {
        $locale = $request->resolvedLocale();
        $market = $request->marketCode();
        $plans = $query->execute($market, $request->programSlug());

        return response()->json([
            'data' => array_map(fn (PricingPlanRead $p): array => CatalogResource::pricingPlan($p, $locale), $plans),
            'meta' => ['locale' => $locale, 'market' => $market, 'count' => count($plans)],
        ])->header('Content-Language', $locale);
    }
}
