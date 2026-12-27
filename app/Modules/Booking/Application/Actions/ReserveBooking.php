<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Actions;

use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use DateTimeImmutable;
use DomainException;
use UnexpectedValueException;

/** Orchestration candidate. No concrete transaction adapter or route is registered. */
final readonly class ReserveBooking
{
    public function __construct(private BookingReservationTransaction $transaction) {}

    public function execute(int $actorAccountId, string $role, BookingReservation $request, DateTimeImmutable $serverNow): string
    {
        if ($role !== 'learner' || $actorAccountId < 1 || $actorAccountId !== $request->learnerAccountId) {
            throw new DomainException('booking_scope_denied');
        }

        $bookingId = $this->transaction->run($request, function () use ($request, $serverNow): string {
            if ($request->slot->startsAt <= $serverNow) {
                throw new DomainException('booking_slot_elapsed');
            }

            if (! $this->transaction->slotAvailable($request)) {
                throw new DomainException('booking_slot_unavailable');
            }

            if (! $this->transaction->reserveCredit($request)) {
                throw new DomainException('booking_entitlement_unavailable');
            }

            $id = $this->transaction->create($request);

            if (trim($id) === '') {
                throw new UnexpectedValueException('booking_missing_identity');
            }

            return $id;
        });

        if (trim($bookingId) === '') {
            throw new UnexpectedValueException('booking_missing_identity');
        }

        return $bookingId;
    }
}
