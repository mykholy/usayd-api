<?php

namespace Tests\Unit\Classroom;

use App\Modules\Classroom\Domain\JoinWindow;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class JoinWindowTest extends TestCase
{
    public function test_open_inclusive_close_exclusive_and_timezone_independent(): void
    {
        $window = new JoinWindow(
            new DateTimeImmutable('2026-12-10T15:50:00Z'),
            new DateTimeImmutable('2026-12-10T16:30:00Z'),
        );

        $this->assertFalse($window->contains(new DateTimeImmutable('2026-12-10T15:49:59.999999Z')));
        $this->assertTrue($window->contains(new DateTimeImmutable('2026-12-10T18:50:00+03:00')));
        $this->assertTrue($window->contains(new DateTimeImmutable('2026-12-10T16:29:59.999999Z')));
        $this->assertFalse($window->contains(new DateTimeImmutable('2026-12-10T16:30:00Z')));
    }

    public function test_invalid_window_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new JoinWindow(
            new DateTimeImmutable('2026-12-10T16:30:00Z'),
            new DateTimeImmutable('2026-12-10T15:50:00Z'),
        );
    }
}
