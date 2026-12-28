<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Persistence;

use App\Models\AuditEvent;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\BookingReservationTransaction;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;
use App\Modules\Booking\Domain\BookingStatus;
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

    public function __construct(
        private readonly SubscriptionCreditPort $credits,
        private readonly TeacherStatusReader $teachers,
    ) {}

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

        if (! $this->teachers->isActiveTeacher((int) $this->lockedSlot->teacher_id)) {
            throw new DomainException('booking_teacher_unavailable');
        }

        if ($this->lockedSlot->program_id !== null && ctype_digit($request->programId)
            && (int) $request->programId > 0
            && (int) $this->lockedSlot->program_id !== (int) $request->programId) {
            throw new DomainException('booking_program_mismatch');
        }

        if (Booking::query()->where('slot_id', $this->lockedSlot->id)->where('status', '!=', BookingStatus::Cancelled->value)->exists()) {
            return false;
        }

        $utc = new DateTimeZone('UTC');
        $startsStr = $this->lockedSlot->starts_at->copy()->setTimezone($utc)->format('Y-m-d H:i:s');
        $endsStr = $this->lockedSlot->ends_at->copy()->setTimezone($utc)->format('Y-m-d H:i:s');

        $learnerOverlap = Booking::query()
            ->where('learner_id', $request->learnerAccountId)
            ->where('status', '!=', BookingStatus::Cancelled->value)
            ->where('starts_at', '<', $endsStr)
            ->where('ends_at', '>', $startsStr)
            ->lockForUpdate()
            ->exists();

        if ($learnerOverlap) {
            throw new DomainException('booking_learner_overlap');
        }

        return true;
    }

    public function reserveCredit(BookingReservation $request): bool
    {
        if (! $this->inTransaction || ! ctype_digit($request->subscriptionId) || (int) $request->subscriptionId < 1) {
            return false;
        }

        $programId = ($this->lockedSlot?->program_id !== null)
            ? (int) $this->lockedSlot->program_id
            : ((ctype_digit($request->programId) && (int) $request->programId > 0) ? (int) $request->programId : null);

        return $this->credits->lockAndReserveOneCredit((int) $request->subscriptionId, $request->learnerAccountId, $programId);
    }

    public function create(BookingReservation $request): string
    {
        if (! $this->inTransaction || $this->lockedSlot === null) {
            throw new DomainException('booking_slot_unavailable');
        }

        $this->lockedSlot->update(['status' => 'reserved']);

        $resolvedProgramId = $this->lockedSlot->program_id !== null
            ? (int) $this->lockedSlot->program_id
            : ((ctype_digit($request->programId) && (int) $request->programId > 0) ? (int) $request->programId : null);

        $booking = Booking::query()->create([
            'learner_id' => $request->learnerAccountId,
            'teacher_id' => (int) $this->lockedSlot->teacher_id,
            'slot_id' => (int) $this->lockedSlot->id,
            'program_id' => $resolvedProgramId,
            'subscription_id' => ctype_digit($request->subscriptionId) ? (int) $request->subscriptionId : null,
            'starts_at' => $this->lockedSlot->starts_at,
            'ends_at' => $this->lockedSlot->ends_at,
            'status' => BookingStatus::Confirmed->value,
        ]);

        AuditEvent::query()->create([
            'actor_id' => $request->learnerAccountId,
            'subject_type' => 'booking',
            'subject_id' => (string) $booking->id,
            'action' => 'booking.created',
            'purpose' => 'Booking reserved with subscription credit via API',
            'metadata' => [
                'slot_id' => (int) $this->lockedSlot->id,
                'teacher_id' => (int) $this->lockedSlot->teacher_id,
                'subscription_id' => $booking->subscription_id,
                'program_id' => $booking->program_id,
            ],
        ]);

        return (string) $booking->id;
    }
}
