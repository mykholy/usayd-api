<?php

declare(strict_types=1);

namespace App\Modules\Payments\Application\Services;

use App\Modules\Catalog\Contracts\PricingPlanQuoteReader;
use App\Modules\Payments\Application\DTOs\QuoteResult;
use App\Modules\Payments\Domain\QuoteBreakdown;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;

final readonly class CheckoutQuoteCalculator
{
    public function __construct(private PricingPlanQuoteReader $plans) {}

    /**
     * Compute an authoritative server-side read-only quote preview.
     * Discounts and taxes cannot be supplied by clients.
     */
    public function calculate(string $planCode, ?string $marketCode = null, ?DateTimeImmutable $now = null): QuoteResult
    {
        $plan = $this->plans->findActivePlanForQuote($planCode, $marketCode);
        if ($plan === null) {
            throw new DomainException('payment_plan_unavailable');
        }

        $breakdown = new QuoteBreakdown($plan['unit_amount_minor'], 0, 0);
        $issuedAt = ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
        $expiresAt = $issuedAt->add(new DateInterval('PT15M'));

        return new QuoteResult(
            planCode: $plan['code'],
            marketCode: $plan['market_code'],
            currencyCode: $plan['currency_code'],
            fractionDigits: $plan['fraction_digits'],
            subtotalMinor: $breakdown->original,
            discountMinor: $breakdown->discount,
            taxMinor: $breakdown->tax,
            totalMinor: $breakdown->total,
            // Read-only quote preview: live charging remains strictly disabled.
            checkoutEnabled: false,
            expiresAt: $expiresAt->format(DateTimeImmutable::ATOM),
        );
    }
}
