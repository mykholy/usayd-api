<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Ports;

use App\Modules\Booking\Application\DTOs\BookingReservation;

interface BookingReservationTransaction
{
    /**
     * Begin one database transaction, acquire the teacher and entitlement locks
     * in a globally consistent order, and roll back every side effect on failure.
     * The concrete adapter must resolve idempotency under the same transaction:
     * same actor/key/body returns the existing result; changed body conflicts.
     * Compare the approved HTTP request identity as well as the resolved reservation
     * fingerprint when applicable; never key globally or debit on a matching replay.
     *
     * @param  callable(): string  $operation
     */
    public function run(BookingReservation $request, callable $operation): string;

    /** Called only inside run(); resolve active assignment, approved availability and overlap. */
    public function slotAvailable(BookingReservation $request): bool;

    /** Called only inside run(); verify ownership, validity, program eligibility and reserve one credit. */
    public function reserveCredit(BookingReservation $request): bool;

    /** Called only inside run(); persist the reservation and link the credit reservation. */
    public function create(BookingReservation $request): string;
}
