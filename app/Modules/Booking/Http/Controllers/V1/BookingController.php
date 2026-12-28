<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Application\Actions\ReserveBooking;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;
use App\Modules\Booking\Application\Queries\FindAvailableSlots;
use App\Modules\Booking\Domain\BookingStatus;
use App\Modules\Booking\Domain\DstSafeTimeParser;
use App\Modules\Booking\Domain\SlotInterval;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Payments\Contracts\SubscriptionCreditPort;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class BookingController
{
    public function __construct(private readonly TeacherStatusReader $teachers) {}

    public function availableSlots(Request $request, AvailableSlotReader $reader): JsonResponse
    {
        $v = $request->validate([
            'from' => ['required', 'string'],
            'to' => ['required', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $timezone = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $from = $this->parseDateInput((string) $v['from'], $timezone, 'from');
        $to = $this->parseDateInput((string) $v['to'], $timezone, 'to');

        if ($to <= $from) {
            throw ApiException::validation(['to' => [__('booking.validation.invalid_datetime')]]);
        }

        $maxSeconds = 31 * 86400;
        if (($to->getTimestamp() - $from->getTimestamp()) > $maxSeconds) {
            throw ApiException::validation(['to' => [__('booking.validation.max_query_range')]]);
        }

        $limit = (int) ($v['limit'] ?? 20);
        $user = $request->user();
        $displayTz = $timezone !== null ? DstSafeTimeParser::assertValidTimezone($timezone) : null;

        if ($user->isLearner() && isset($v['program_id'], $v['teacher_id']) && $from >= $now) {
            try {
                $slots = (new FindAvailableSlots($reader, $maxSeconds, 50))
                    ->execute((int) $user->id, 'learner', (string) $v['program_id'], (string) $v['teacher_id'], new SlotInterval($from, $to), $limit, $now);

                return response()->json(['data' => array_map(
                    fn ($s): array => $this->withLocalTimes([
                        'id' => (int) $s->id, 'teacher_id' => (int) $s->teacherId, 'program_id' => (int) $s->programId,
                        'starts_at' => $s->interval->startsAt->format(DATE_ATOM), 'ends_at' => $s->interval->endsAt->format(DATE_ATOM), 'status' => 'open',
                    ], $s->interval->startsAt, $s->interval->endsAt, $displayTz),
                    $slots,
                )]);
            } catch (InvalidArgumentException) {
                throw ApiException::validation();
            }
        }

        $baseQuery = AvailabilitySlot::query()
            ->where('status', 'open')
            ->where('starts_at', '>', $now->format('Y-m-d H:i:s'))
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('ends_at', '<=', $to->format('Y-m-d H:i:s'))
            ->when(isset($v['program_id']), fn ($q) => $q->where('program_id', (int) $v['program_id']))
            ->when(isset($v['teacher_id']), fn ($q) => $q->where('teacher_id', (int) $v['teacher_id']))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('bookings')
                    ->whereColumn('bookings.slot_id', 'availability_slots.id')
                    ->where('bookings.status', '!=', BookingStatus::Cancelled->value);
            });

        if (isset($v['teacher_id'])) {
            if (! $this->teachers->isActiveTeacher((int) $v['teacher_id'])) {
                return response()->json(['data' => []]);
            }
        } else {
            $candidateTeacherIds = (clone $baseQuery)->distinct()->pluck('teacher_id')->map(static fn ($id): int => (int) $id)->all();
            $activeTeacherIds = $this->teachers->filterActiveTeacherIds($candidateTeacherIds);
            if ($activeTeacherIds === []) {
                return response()->json(['data' => []]);
            }
            $baseQuery->whereIn('teacher_id', $activeTeacherIds);
        }

        $rows = $baseQuery->orderBy('starts_at')->orderBy('id')->limit($limit)->get();

        return response()->json(['data' => $rows->map(function (AvailabilitySlot $s) use ($utc, $displayTz): array {
            $startsAt = DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc);
            $endsAt = DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc);

            return $this->withLocalTimes([
                'id' => (int) $s->id, 'teacher_id' => (int) $s->teacher_id, 'program_id' => $s->program_id,
                'starts_at' => $startsAt->format(DATE_ATOM),
                'ends_at' => $endsAt->format(DATE_ATOM),
                'status' => $s->status,
            ], $startsAt, $endsAt, $displayTz);
        })->values()->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'status' => ['nullable', 'string', 'in:pending,confirmed,completed,cancelled'],
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'scope' => ['nullable', 'string', 'in:upcoming,past'],
            'sort' => ['nullable', 'string', 'in:asc,desc'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $user = $request->user();
        $utc = new DateTimeZone('UTC');
        $nowStr = (new DateTimeImmutable('now', $utc))->format('Y-m-d H:i:s');
        $timezone = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $displayTz = $timezone !== null ? $this->resolveDisplayTimezone($timezone) : null;
        $sortDir = (string) ($v['sort'] ?? 'asc');

        $query = Booking::query()
            ->when($user->isLearner(), fn ($q) => $q->where('learner_id', $user->id))
            ->when($user->isTeacher(), fn ($q) => $q->where('teacher_id', $user->id))
            ->when(! $user->isLearner() && ! $user->isTeacher() && ! $user->isAdmin(), fn () => throw ApiException::forbidden());

        if (isset($v['status'])) {
            $query->where('status', (string) $v['status']);
        }
        if (isset($v['teacher_id'])) {
            $query->where('teacher_id', (int) $v['teacher_id']);
        }
        if (isset($v['program_id'])) {
            $query->where('program_id', (int) $v['program_id']);
        }
        if (isset($v['scope'])) {
            $query->where('ends_at', $v['scope'] === 'upcoming' ? '>' : '<=', $nowStr);
        }
        if (isset($v['from'])) {
            $query->where('ends_at', '>', $this->parseDateInput((string) $v['from'], $timezone, 'from')->format('Y-m-d H:i:s'));
        }
        if (isset($v['to'])) {
            $query->where('starts_at', '<', $this->parseDateInput((string) $v['to'], $timezone, 'to')->format('Y-m-d H:i:s'));
        }

        $total = (clone $query)->count();
        $items = $query->orderBy('starts_at', $sortDir)->orderBy('id', $sortDir)->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (Booking $b): array => $this->serialize($b, $displayTz))->values()->all(),
            'meta' => ['total' => $total, 'per_page' => $perPage, 'current_page' => $page, 'last_page' => max(1, (int) ceil($total / $perPage))],
        ]);
    }

    public function store(Request $request, ReserveBooking $reserve): JsonResponse
    {
        $user = $request->user();
        if (! $user->isLearner()) {
            throw ApiException::forbidden();
        }

        $v = $request->validate([
            'slot_id' => ['required', 'integer', 'min:1'],
            'subscription_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $slot = AvailabilitySlot::query()->find((int) $v['slot_id']);
        if ($slot === null) {
            throw ApiException::notFound();
        }

        try {
            if (isset($v['subscription_id'])) {
                $res = new BookingReservation(
                    (int) $user->id,
                    (string) $slot->teacher_id,
                    (string) ($slot->program_id ?? '0'),
                    (string) $v['subscription_id'],
                    new SlotInterval(
                        DateTimeImmutable::createFromInterface($slot->starts_at)->setTimezone($utc),
                        DateTimeImmutable::createFromInterface($slot->ends_at)->setTimezone($utc),
                    ),
                    (string) ($request->header('Idempotency-Key') ?: 'booking-'.$user->id.'-'.$slot->id),
                );
                $booking = Booking::query()->findOrFail((int) $reserve->execute((int) $user->id, 'learner', $res, $now));
            } else {
                $booking = ResilientTransaction::run(function () use ($slot, $user, $now, $utc): Booking {
                    $locked = AvailabilitySlot::query()->whereKey($slot->id)->lockForUpdate()->firstOrFail();
                    $startsAt = DateTimeImmutable::createFromInterface($locked->starts_at)->setTimezone($utc);
                    $endsAt = DateTimeImmutable::createFromInterface($locked->ends_at)->setTimezone($utc);

                    if ($startsAt <= $now) {
                        throw new DomainException('booking_slot_elapsed');
                    }

                    if ($locked->status !== 'open' || Booking::query()->where('slot_id', $locked->id)->where('status', '!=', BookingStatus::Cancelled->value)->exists()) {
                        throw new DomainException('booking_slot_unavailable');
                    }

                    if (! $this->isActiveTeacher((int) $locked->teacher_id)) {
                        throw new DomainException('booking_teacher_unavailable');
                    }

                    if ($this->hasLearnerOverlap((int) $user->id, $startsAt, $endsAt, null)) {
                        throw new DomainException('booking_learner_overlap');
                    }

                    $locked->update(['status' => 'reserved']);

                    $created = Booking::query()->create([
                        'learner_id' => $user->id,
                        'teacher_id' => $locked->teacher_id,
                        'slot_id' => $locked->id,
                        'program_id' => $locked->program_id,
                        'starts_at' => $locked->starts_at,
                        'ends_at' => $locked->ends_at,
                        'status' => BookingStatus::Confirmed->value,
                    ]);

                    AuditEvent::query()->create([
                        'actor_id' => $user->id,
                        'subject_type' => 'booking',
                        'subject_id' => (string) $created->id,
                        'action' => 'booking.created',
                        'purpose' => 'Booking created via API',
                        'metadata' => [
                            'slot_id' => (int) $locked->id,
                            'teacher_id' => (int) $locked->teacher_id,
                            'subscription_id' => null,
                            'program_id' => $locked->program_id,
                        ],
                    ]);

                    return $created;
                });
            }
        } catch (DomainException $e) {
            throw $this->conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                throw $this->conflict('booking_slot_unavailable');
            }
            throw $e;
        }

        return response()->json(['data' => $this->serialize($booking)], 201);
    }

    public function cancel(Request $request, string $bookingId, SubscriptionCreditPort $credits): JsonResponse
    {
        if (! ctype_digit($bookingId)) {
            throw ApiException::notFound();
        }

        $v = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();
        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);

        try {
            $booking = ResilientTransaction::run(function () use ($bookingId, $user, $v, $now, $utc, $credits): Booking {
                // Consistent lock order: booking -> slot -> subscription.
                $booking = Booking::query()->whereKey((int) $bookingId)->lockForUpdate()->first();
                if ($booking === null) {
                    throw ApiException::notFound();
                }

                if (! $user->isAdmin() && (int) $user->id !== (int) $booking->learner_id && (int) $user->id !== (int) $booking->teacher_id) {
                    throw ApiException::forbidden();
                }

                $currentStatus = BookingStatus::tryFrom((string) $booking->status);
                if ($currentStatus === null || ! $currentStatus->canBeCancelled()) {
                    throw new DomainException('booking_cannot_be_cancelled');
                }

                $startsAt = DateTimeImmutable::createFromInterface($booking->starts_at)->setTimezone($utc);
                if (! $user->isAdmin()) {
                    if ($startsAt <= $now) {
                        throw new DomainException('booking_already_started');
                    }

                    $cutoffMinutes = (int) config('booking.cancellation_cutoff_minutes', 0);
                    if ($cutoffMinutes > 0 && $startsAt->getTimestamp() - $now->getTimestamp() < $cutoffMinutes * 60) {
                        throw new DomainException('booking_cancellation_cutoff');
                    }
                }

                $slot = AvailabilitySlot::query()->whereKey((int) $booking->slot_id)->lockForUpdate()->first();
                $previousStatus = (string) $booking->status;
                $booking->update(['status' => BookingStatus::Cancelled->value]);
                if ($slot !== null && $slot->status === 'reserved') {
                    $slot->update(['status' => 'open']);
                }

                $creditRestored = false;
                if ($booking->subscription_id !== null) {
                    $creditRestored = $credits->lockAndRestoreOneCredit((int) $booking->subscription_id, (int) $booking->learner_id);
                }

                $cancelledByRole = $user->isAdmin()
                    ? 'admin'
                    : ((int) $user->id === (int) $booking->teacher_id ? 'teacher' : 'learner');

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'booking',
                    'subject_id' => (string) $booking->id,
                    'action' => 'booking.cancelled',
                    'purpose' => 'Booking cancelled via API',
                    'metadata' => [
                        'slot_id' => (int) $booking->slot_id,
                        'subscription_id' => $booking->subscription_id,
                        'credit_restored' => $creditRestored,
                        'cancelled_by_role' => $cancelledByRole,
                        'previous_status' => $previousStatus,
                        'reason' => $v['reason'] ?? null,
                    ],
                ]);

                return $booking;
            });
        } catch (DomainException $e) {
            throw $this->conflict($e->getMessage());
        }

        return response()->json(['data' => $this->serialize($booking)]);
    }

    public function reschedule(Request $request, string $bookingId): JsonResponse
    {
        if (! ctype_digit($bookingId)) {
            throw ApiException::notFound();
        }

        $v = $request->validate([
            'slot_id' => ['required', 'integer', 'min:1'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $newSlotId = (int) $v['slot_id'];
        $user = $request->user();
        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);

        try {
            $booking = ResilientTransaction::run(function () use ($bookingId, $newSlotId, $user, $v, $now, $utc): Booking {
                $booking = Booking::query()->whereKey((int) $bookingId)->lockForUpdate()->first();
                if ($booking === null) {
                    throw ApiException::notFound();
                }

                if (! $user->isAdmin() && (int) $user->id !== (int) $booking->learner_id && (int) $user->id !== (int) $booking->teacher_id) {
                    throw ApiException::forbidden();
                }

                $currentStatus = BookingStatus::tryFrom((string) $booking->status);
                if ($currentStatus === null || ! $currentStatus->canBeRescheduled()) {
                    throw new DomainException('booking_cannot_be_rescheduled');
                }

                $currentStart = DateTimeImmutable::createFromInterface($booking->starts_at)->setTimezone($utc);
                if (! $user->isAdmin()) {
                    if ($currentStart <= $now) {
                        throw new DomainException('booking_already_started');
                    }

                    $cutoffMinutes = (int) config('booking.reschedule_cutoff_minutes', 0);
                    if ($cutoffMinutes > 0 && $currentStart->getTimestamp() - $now->getTimestamp() < $cutoffMinutes * 60) {
                        throw new DomainException('booking_reschedule_cutoff');
                    }
                }

                $oldSlotId = (int) $booking->slot_id;
                if ($newSlotId === $oldSlotId) {
                    throw new DomainException('booking_same_slot');
                }

                // Lock slots in deterministic ascending ID order to avoid deadlocks.
                $ids = [$oldSlotId, $newSlotId];
                sort($ids);
                $lockedSlots = AvailabilitySlot::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');

                $newSlot = $lockedSlots->get($newSlotId);
                if ($newSlot === null) {
                    throw ApiException::notFound();
                }

                $newStart = DateTimeImmutable::createFromInterface($newSlot->starts_at)->setTimezone($utc);
                $newEnd = DateTimeImmutable::createFromInterface($newSlot->ends_at)->setTimezone($utc);
                if ($newStart <= $now) {
                    throw new DomainException('booking_slot_elapsed');
                }

                $newSlotTaken = Booking::query()
                    ->where('slot_id', $newSlotId)
                    ->where('status', '!=', BookingStatus::Cancelled->value)
                    ->exists();

                if ($newSlot->status !== 'open' || $newSlotTaken) {
                    throw new DomainException('booking_slot_unavailable');
                }

                if (! $this->isActiveTeacher((int) $newSlot->teacher_id)) {
                    throw new DomainException('booking_teacher_unavailable');
                }

                if ($booking->program_id !== null && $newSlot->program_id !== null
                    && (int) $booking->program_id !== (int) $newSlot->program_id) {
                    throw new DomainException('booking_program_mismatch');
                }

                if ($this->hasLearnerOverlap((int) $booking->learner_id, $newStart, $newEnd, (int) $booking->id)) {
                    throw new DomainException('booking_learner_overlap');
                }

                $oldTeacherId = (int) $booking->teacher_id;
                $oldSlot = $lockedSlots->get($oldSlotId);
                if ($oldSlot !== null && $oldSlot->status === 'reserved') {
                    $oldSlot->update(['status' => 'open']);
                }

                $newSlot->update(['status' => 'reserved']);
                $booking->update([
                    'slot_id' => $newSlotId,
                    'teacher_id' => (int) $newSlot->teacher_id,
                    'program_id' => $newSlot->program_id ?? $booking->program_id,
                    'starts_at' => $newSlot->starts_at,
                    'ends_at' => $newSlot->ends_at,
                ]);

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'booking',
                    'subject_id' => (string) $booking->id,
                    'action' => 'booking.rescheduled',
                    'purpose' => 'Booking rescheduled via API',
                    'metadata' => [
                        'old_slot_id' => $oldSlotId,
                        'new_slot_id' => $newSlotId,
                        'old_teacher_id' => $oldTeacherId,
                        'new_teacher_id' => (int) $newSlot->teacher_id,
                        'reason' => $v['reason'] ?? null,
                    ],
                ]);

                return $booking;
            });
        } catch (DomainException $e) {
            throw $this->conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                throw $this->conflict('booking_slot_unavailable');
            }
            throw $e;
        }

        return response()->json(['data' => $this->serialize($booking)]);
    }

    private function isActiveTeacher(int $teacherId): bool
    {
        return $this->teachers->isActiveTeacher($teacherId);
    }

    private function hasLearnerOverlap(int $learnerId, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, ?int $excludeBookingId): bool
    {
        $utc = new DateTimeZone('UTC');

        return Booking::query()
            ->where('learner_id', $learnerId)
            ->where('status', '!=', BookingStatus::Cancelled->value)
            ->when($excludeBookingId !== null, fn ($q) => $q->where('id', '!=', $excludeBookingId))
            ->where('starts_at', '<', $endsAt->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->where('ends_at', '>', $startsAt->setTimezone($utc)->format('Y-m-d H:i:s'))
            ->lockForUpdate()
            ->exists();
    }

    private function parseDateInput(string $value, ?string $timezone, string $field): DateTimeImmutable
    {
        $offeredOffsets = null;
        try {
            return DstSafeTimeParser::parseToUtc($value, $timezone, null, $offeredOffsets);
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage();
            $targetField = $code === 'booking_invalid_timezone' ? 'timezone' : $field;
            $message = __('booking.errors.'.$code);
            if ($message === 'booking.errors.'.$code) {
                $message = __('booking.validation.invalid_datetime');
            }
            $extensions = ['reason' => $code];
            if ($offeredOffsets !== null) {
                $extensions['offered_offsets'] = $offeredOffsets;
            }

            throw new ApiException(422, 'VALIDATION_FAILED', $message, null, [$targetField => [$message]], $extensions);
        }
    }

    private function conflict(string $code): ApiException
    {
        $key = 'booking.errors.'.$code;
        $translated = __($key);

        return new ApiException(
            409,
            'CONFLICT',
            $translated !== $key ? $translated : $code,
            null,
            [],
            ['reason' => $code],
        );
    }

    private function resolveDisplayTimezone(string $timezone): DateTimeZone
    {
        try {
            return DstSafeTimeParser::assertValidTimezone($timezone);
        } catch (InvalidArgumentException) {
            $message = __('booking.errors.booking_invalid_timezone');

            throw new ApiException(422, 'VALIDATION_FAILED', $message, null, ['timezone' => [$message]], ['reason' => 'booking_invalid_timezone']);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function withLocalTimes(array $data, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt, ?DateTimeZone $displayTz): array
    {
        if ($displayTz !== null) {
            $data['display_timezone'] = $displayTz->getName();
            $data['starts_at_local'] = $startsAt->setTimezone($displayTz)->format(DATE_ATOM);
            $data['ends_at_local'] = $endsAt->setTimezone($displayTz)->format(DATE_ATOM);
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function serialize(Booking $b, ?DateTimeZone $displayTz = null): array
    {
        $utc = new DateTimeZone('UTC');
        $startsAt = DateTimeImmutable::createFromInterface($b->starts_at)->setTimezone($utc);
        $endsAt = DateTimeImmutable::createFromInterface($b->ends_at)->setTimezone($utc);

        return $this->withLocalTimes([
            'id' => (int) $b->id, 'learner_id' => (int) $b->learner_id, 'teacher_id' => (int) $b->teacher_id,
            'slot_id' => (int) $b->slot_id, 'program_id' => $b->program_id, 'subscription_id' => $b->subscription_id,
            'starts_at' => $startsAt->format(DATE_ATOM),
            'ends_at' => $endsAt->format(DATE_ATOM),
            'status' => $b->status, 'meeting_url' => $b->meeting_url,
        ], $startsAt, $endsAt, $displayTz);
    }
}
