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

    /**
     * Find an active pricing plan including identifiers needed for sandbox checkout.
     *
     * @return array{id: int, program_id: int|null, lessons_per_month: int, code: string, market_code: string, currency_code: string, unit_amount_minor: int, fraction_digits: int}|null
     */
    public function findActivePlanForCheckout(string $planCode, ?string $marketCode = null): ?array;
}
