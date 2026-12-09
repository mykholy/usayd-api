<?php

namespace App\Modules\Payments\Domain;

use InvalidArgumentException;

/** Amounts are minor units of one already validated charge currency. */
final readonly class QuoteBreakdown
{
    public int $total;

    public function __construct(
        public int $original,
        public int $discount,
        public int $tax,
    ) {
        if ($original < 0 || $discount < 0 || $tax < 0 || $discount > $original) {
            throw new InvalidArgumentException('invalid_quote_amounts');
        }

        $net = $original - $discount;

        if ($tax > PHP_INT_MAX - $net) {
            throw new InvalidArgumentException('quote_amount_overflow');
        }

        $this->total = $net + $tax;
    }
}
