<?php

declare(strict_types=1);

namespace Tests\Unit\Payments;

use App\Modules\Payments\Application\DTOs\SubscriptionRead;
use App\Modules\Payments\Application\Ports\SubscriptionReader;
use App\Modules\Payments\Application\Queries\ListOwnSubscriptions;
use DomainException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

class ListOwnSubscriptionsTest extends TestCase
{
    public function test_own_subscription_page_is_returned(): void
    {
        $row = new SubscriptionRead('sub-1', 7, 'pkg-1', 'active', 4);
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->expects($this->once())->method('forLearner')->with(7, 20)->willReturn([$row]);

        $this->assertSame([$row], (new ListOwnSubscriptions($reader))->execute(7, 'learner', 20));
    }

    public function test_staff_role_cannot_use_learner_query(): void
    {
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->expects($this->never())->method('forLearner');
        $this->expectException(DomainException::class);

        (new ListOwnSubscriptions($reader))->execute(7, 'admin', 20);
    }

    public function test_wrong_owner_result_is_rejected(): void
    {
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->method('forLearner')->willReturn([new SubscriptionRead('sub-2', 8, 'pkg-1', 'active', 3)]);
        $this->expectException(UnexpectedValueException::class);

        (new ListOwnSubscriptions($reader))->execute(7, 'learner', 20);
    }

    public function test_invalid_page_size_is_rejected_before_read(): void
    {
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->expects($this->never())->method('forLearner');
        $this->expectException(InvalidArgumentException::class);

        (new ListOwnSubscriptions($reader))->execute(7, 'learner', 101);
    }

    public function test_duplicate_subscription_is_rejected(): void
    {
        $row = new SubscriptionRead('sub-1', 7, 'pkg-1', 'active', 4);
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->method('forLearner')->willReturn([$row, $row]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('subscription_reader_duplicate_violation');

        (new ListOwnSubscriptions($reader))->execute(7, 'learner', 20);
    }

    public function test_associative_reader_result_is_rejected(): void
    {
        $row = new SubscriptionRead('sub-1', 7, 'pkg-1', 'active', 4);
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->method('forLearner')->willReturn(['sub-1' => $row]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('subscription_reader_shape_violation');

        (new ListOwnSubscriptions($reader))->execute(7, 'learner', 20);
    }

    public function test_reader_cannot_exceed_page_limit(): void
    {
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->method('forLearner')->willReturn([
            new SubscriptionRead('sub-1', 7, 'pkg-1', 'active', 4),
            new SubscriptionRead('sub-2', 7, 'pkg-1', 'active', 2),
        ]);
        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('subscription_reader_limit_violation');

        (new ListOwnSubscriptions($reader))->execute(7, 'learner', 1);
    }

    public function test_empty_subscription_page_is_valid(): void
    {
        $reader = $this->createMock(SubscriptionReader::class);
        $reader->expects($this->once())->method('forLearner')->with(7, 1)->willReturn([]);

        $this->assertSame([], (new ListOwnSubscriptions($reader))->execute(7, 'learner', 1));
    }
}
