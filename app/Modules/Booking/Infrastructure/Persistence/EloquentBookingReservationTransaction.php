<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Persistence;

use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Payments\Contracts\SubscriptionCreditPort;
use App\Support\Database\ResilientTransaction;
use DateTimeZone;
use DomainException;
use Illuminate\Database\QueryException;

final class EloquentBookingReservationTransaction implements BookingReservationTransaction
{
    private ?AvailabilitySlot $lockedSlot = null;

    private bool $inTransaction = false;

    public function __construct(private readonly SubscriptionCreditPort $credits) {}

    public function run(BookingReservation $request, callable $operation): string
    {
        return ResilientTransaction::run(function () use ($request, $operation): string {
            $utc = new DateTimeZone('UTC');
            $previousSlot = $this->lockedSlot;
            $previousFlag = $this->inTransaction;
            $this->inTransaction = true;
            $this->lockedSlot = null;

            try {
                // Consistent lock order: availability slot first, subscription second (inside reserveCredit).
                if (ctype_digit($request->teacherId)) {
                    $this->lockedSlot = AvailabilitySlot::query()
                        ->where('teacher_id', (int) $request->teacherId)
                        ->where('starts_at', $request->slot->startsAt->setTimezone($utc)->format('Y-m-d H:i:s'))
                        ->lockForUpdate()
                        ->first();
                }

                return (string) $operation();
            } catch (QueryException $e) {
                $errorCode = (int) ($e->errorInfo[1] ?? 0);
                if ($errorCode === 1062 || $e->getCode() === '23000') {
                    throw new DomainException('booking_slot_unavailable', 0, $e);
                }

                throw $e;
            } finally {
                $this->lockedSlot = $previousSlot;
                $this->inTransaction = $previousFlag;
            }
        });
    }

    public function slotAvailable(BookingReservation $request): bool
    {
        if (! $this->inTransaction || $this->lockedSlot === null || $this->lockedSlot->status !== 'open') {
            return false;
        }

        if ($this->lockedSlot->program_id !== null && ctype_digit($request->programId)
            && (int) $this->lockedSlot->program_id !== (int) $request->programId) {
            return false;
        }

        return ! Booking::query()->where('slot_id', $this->lockedSlot->id)->where('status', '!=', 'cancelled')->exists();
    }

    public function reserveCredit(BookingReservation $request): bool
    {
        if (! $this->inTransaction || ! ctype_digit($request->subscriptionId)) {
            return false;
        }

        $programId = ctype_digit($request->programId) ? (int) $request->programId : null;

        return $this->credits->lockAndReserveOneCredit((int) $request->subscriptionId, $request->learnerAccountId, $programId);
    }

    public function create(BookingReservation $request): string
    {
        if (! $this->inTransaction || $this->lockedSlot === null) {
            throw new DomainException('booking_slot_unavailable');
        }

        $this->lockedSlot->update(['status' => 'reserved']);

        $booking = Booking::query()->create([
            'learner_id' => $request->learnerAccountId,
            'teacher_id' => (int) $this->lockedSlot->teacher_id,
            'slot_id' => (int) $this->lockedSlot->id,
            'program_id' => ctype_digit($request->programId) ? (int) $request->programId : $this->lockedSlot->program_id,
            'subscription_id' => ctype_digit($request->subscriptionId) ? (int) $request->subscriptionId : null,
            'starts_at' => $this->lockedSlot->starts_at,
            'ends_at' => $this->lockedSlot->ends_at,
            'status' => 'confirmed',
        ]);

        return (string) $booking->id;
    }
}
