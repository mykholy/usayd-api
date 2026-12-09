<?php

namespace Tests\Unit\Payments;

use App\Modules\Payments\Domain\QuoteBreakdown;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class QuoteBreakdownTest extends TestCase
{
    public function test_integer_minor_units_reconcile_exactly(): void
    {
        $this->assertSame(10350, (new QuoteBreakdown(10000, 1000, 1350))->total);
        $this->assertSame(0, (new QuoteBreakdown(100, 100, 0))->total);
        $this->assertSame(PHP_INT_MAX, (new QuoteBreakdown(PHP_INT_MAX, 1, 1))->total);
    }

    public function test_discount_above_original_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new QuoteBreakdown(100, 101, 0);
    }

    public function test_negative_tax_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new QuoteBreakdown(100, 0, -1);
    }

    public function test_overflow_is_rejected_before_addition(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new QuoteBreakdown(PHP_INT_MAX, 0, 1);
    }
}
