<?php

declare(strict_types=1);

namespace Tests\Feature\Booking;

use App\Modules\Booking\Application\Actions\ReserveBooking;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use App\Modules\Booking\Domain\SlotInterval;
use DateTimeImmutable;
use DomainException;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * Disposable MySQL transaction proof for the application port, not a production adapter.
 * Temporary InnoDB tables are session-local and deliberately not migrations.
 */
final class BookingTransactionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        self::assertSame('mysql', DB::connection()->getDriverName());
        DB::statement('CREATE TEMPORARY TABLE usayd_test_booking_credits (id VARCHAR(64) PRIMARY KEY, remaining INT NOT NULL) ENGINE=InnoDB');
        DB::statement('CREATE TEMPORARY TABLE usayd_test_booking_reservations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, learner_id BIGINT NOT NULL, retry_key VARBINARY(128) NOT NULL, fingerprint CHAR(64) NOT NULL, UNIQUE (learner_id, retry_key)) ENGINE=InnoDB');
        DB::table('usayd_test_booking_credits')->insert(['id' => 'fixture-credit', 'remaining' => 2]);
    }

    protected function tearDown(): void
    {
        try {
            DB::statement('DROP TEMPORARY TABLE IF EXISTS usayd_test_booking_reservations');
            DB::statement('DROP TEMPORARY TABLE IF EXISTS usayd_test_booking_credits');
        } finally {
            parent::tearDown();
        }
    }

    public function test_failed_creation_rolls_back_credit_and_insert_then_retry_succeeds(): void
    {
        $request = $this->reservation();
        try {
            (new ReserveBooking($this->adapter(true)))->execute(7, 'learner', $request, $this->serverNow());
            self::fail('Expected injected persistence failure');
        } catch (RuntimeException $exception) {
            self::assertSame('fixture_insert_failed', $exception->getMessage());
        }

        self::assertSame(2, (int) DB::table('usayd_test_booking_credits')->value('remaining'));
        self::assertSame(0, DB::table('usayd_test_booking_reservations')->count());

        $id = (new ReserveBooking($this->adapter()))->execute(7, 'learner', $request, $this->serverNow());
        self::assertNotSame('', $id);
        self::assertSame(1, (int) DB::table('usayd_test_booking_credits')->value('remaining'));
        self::assertSame(1, DB::table('usayd_test_booking_reservations')->count());
    }

    public function test_identical_replay_and_changed_body_do_not_debit_again(): void
    {
        $action = new ReserveBooking($this->adapter());
        $request = $this->reservation();
        $id = $action->execute(7, 'learner', $request, $this->serverNow());

        self::assertSame($id, $action->execute(7, 'learner', $request, $this->serverNow()));

        try {
            $action->execute(7, 'learner', $this->reservation('other-program'), $this->serverNow());
            self::fail('Expected changed-body conflict');
        } catch (DomainException $exception) {
            self::assertSame('fixture_replay_mismatch', $exception->getMessage());
        }

        self::assertSame(1, (int) DB::table('usayd_test_booking_credits')->value('remaining'));
        self::assertSame(1, DB::table('usayd_test_booking_reservations')->count());
    }

    private function reservation(string $program = 'fixture-program'): BookingReservation
    {
        return new BookingReservation(7, 'fixture-teacher', $program, 'fixture-credit',
            new SlotInterval(new DateTimeImmutable('2026-12-20T10:00:00Z'), new DateTimeImmutable('2026-12-20T10:30:00Z')),
            'fixture-booking-retry');
    }

    private function serverNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-20T09:00:00Z');
    }

    private function adapter(bool $failAfterInsert = false): BookingReservationTransaction
    {
        return new class($failAfterInsert) implements BookingReservationTransaction
        {
            public function __construct(private readonly bool $failAfterInsert) {}

            public function run(BookingReservation $request, callable $operation): string
            {
                return DB::transaction(function () use ($request, $operation): string {
                    DB::table('usayd_test_booking_credits')->where('id', $request->subscriptionId)->lockForUpdate()->first();
                    $previous = DB::table('usayd_test_booking_reservations')
                        ->where('learner_id', $request->learnerAccountId)
                        ->where('retry_key', $request->idempotencyKey)->first();

                    if ($previous !== null) {
                        if (! hash_equals($previous->fingerprint, $request->fingerprint())) {
                            throw new DomainException('fixture_replay_mismatch');
                        }

                        return (string) $previous->id;
                    }

                    return $operation();
                });
            }

            public function slotAvailable(BookingReservation $request): bool
            {
                // Availability is a fixed test input; this harness does not prove overlap locking.
                return true;
            }

            public function reserveCredit(BookingReservation $request): bool
            {
                return DB::table('usayd_test_booking_credits')
                    ->where('id', $request->subscriptionId)
                    ->where('remaining', '>', 0)->decrement('remaining') === 1;
            }

            public function create(BookingReservation $request): string
            {
                $id = DB::table('usayd_test_booking_reservations')->insertGetId([
                    'learner_id' => $request->learnerAccountId,
                    'retry_key' => $request->idempotencyKey,
                    'fingerprint' => $request->fingerprint(),
                ]);

                if ($this->failAfterInsert) {
                    throw new RuntimeException('fixture_insert_failed');
                }

                return (string) $id;
            }
        };
    }
}
