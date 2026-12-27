<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Contracts;

interface PricingPlanQuoteReader
{
    /**
     * Find an active pricing plan belonging to an active market.
     *
     * @return array{code: string, market_code: string, currency_code: string, unit_amount_minor: int, fraction_digits: int}|null
     */
    public function findActivePlanForQuote(string $planCode, ?string $marketCode = null): ?array;
}
