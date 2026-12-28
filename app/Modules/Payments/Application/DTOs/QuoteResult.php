<?php

declare(strict_types=1);

namespace App\Modules\Payments\Application\DTOs;

final readonly class QuoteResult
{
    public function __construct(
        public string $planCode,
        public string $marketCode,
        public string $currencyCode,
        public int $fractionDigits,
        public int $subtotalMinor,
        public int $discountMinor,
        public int $taxMinor,
        public int $totalMinor,
        public bool $checkoutEnabled,
        public string $expiresAt,
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'plan_code' => $this->planCode,
            'market_code' => $this->marketCode,
            'currency_code' => $this->currencyCode,
            'fraction_digits' => $this->fractionDigits,
            'subtotal_minor' => $this->subtotalMinor,
            'discount_minor' => $this->discountMinor,
            'tax_minor' => $this->taxMinor,
            'total_minor' => $this->totalMinor,
            'checkout_enabled' => $this->checkoutEnabled,
            'expires_at' => $this->expiresAt,
        ];
    }
}
