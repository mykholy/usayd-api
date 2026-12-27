<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Application\Actions\ReserveBooking;
use App\Modules\Booking\Application\DTOs\BookingReservation;
use App\Modules\Booking\Application\Ports\AvailableSlotReader;
use App\Modules\Booking\Application\Queries\FindAvailableSlots;
use App\Modules\Booking\Domain\SlotInterval;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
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
    public function availableSlots(Request $request, AvailableSlotReader $reader): JsonResponse
    {
        $v = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $from = (new DateTimeImmutable($v['from']))->setTimezone($utc);
        $to = (new DateTimeImmutable($v['to']))->setTimezone($utc);
        $maxSeconds = 31 * 86400;

        if (($to->getTimestamp() - $from->getTimestamp()) > $maxSeconds) {
            throw ApiException::validation(['to' => ['Maximum query range is 31 days.']]);
        }

        $limit = (int) ($v['limit'] ?? 20);
        $user = $request->user();

        if ($user->isLearner() && isset($v['program_id'], $v['teacher_id']) && $from >= $now) {
            try {
                $slots = (new FindAvailableSlots($reader, $maxSeconds, 50))
                    ->execute((int) $user->id, 'learner', (string) $v['program_id'], (string) $v['teacher_id'], new SlotInterval($from, $to), $limit, $now);

                return response()->json(['data' => array_map(fn ($s): array => [
                    'id' => (int) $s->id, 'teacher_id' => (int) $s->teacherId, 'program_id' => (int) $s->programId,
                    'starts_at' => $s->interval->startsAt->format(DATE_ATOM), 'ends_at' => $s->interval->endsAt->format(DATE_ATOM), 'status' => 'open',
                ], $slots)]);
            } catch (InvalidArgumentException) {
                throw ApiException::validation();
            }
        }

        $rows = AvailabilitySlot::query()
            ->where('status', 'open')
            ->where('starts_at', '>', $now->format('Y-m-d H:i:s'))
            ->where('starts_at', '>=', $from->format('Y-m-d H:i:s'))
            ->where('ends_at', '<=', $to->format('Y-m-d H:i:s'))
            ->when(isset($v['program_id']), fn ($q) => $q->where('program_id', (int) $v['program_id']))
            ->when(isset($v['teacher_id']), fn ($q) => $q->where('teacher_id', (int) $v['teacher_id']))
            ->orderBy('starts_at')->orderBy('id')->limit($limit)->get();

        return response()->json(['data' => $rows->map(fn (AvailabilitySlot $s): array => [
            'id' => (int) $s->id, 'teacher_id' => (int) $s->teacher_id, 'program_id' => $s->program_id,
            'starts_at' => DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc)->format(DATE_ATOM),
            'ends_at' => DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc)->format(DATE_ATOM),
            'status' => $s->status,
        ])->values()->all()]);
    }

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate(['page' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:50']]);
        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $user = $request->user();

        $query = Booking::query()
            ->when($user->isLearner(), fn ($q) => $q->where('learner_id', $user->id))
            ->when($user->isTeacher(), fn ($q) => $q->where('teacher_id', $user->id))
            ->when(! $user->isLearner() && ! $user->isTeacher() && ! $user->isAdmin(), fn () => throw ApiException::forbidden());

        $total = (clone $query)->count();
        $items = $query->orderBy('starts_at')->orderBy('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (Booking $b): array => $this->serialize($b))->values()->all(),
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
                    new SlotInterval(DateTimeImmutable::createFromInterface($slot->starts_at)->setTimezone($utc), DateTimeImmutable::createFromInterface($slot->ends_at)->setTimezone($utc)),
                    (string) ($request->header('Idempotency-Key') ?: 'booking-'.$user->id.'-'.$slot->id),
                );
                $booking = Booking::query()->findOrFail((int) $reserve->execute((int) $user->id, 'learner', $res, $now));
            } else {
                $booking = ResilientTransaction::run(function () use ($slot, $user, $now, $utc): Booking {
                    $locked = AvailabilitySlot::query()->whereKey($slot->id)->lockForUpdate()->firstOrFail();
                    if ($locked->status !== 'open' || DateTimeImmutable::createFromInterface($locked->starts_at)->setTimezone($utc) <= $now || Booking::query()->where('slot_id', $locked->id)->where('status', '!=', 'cancelled')->exists()) {
                        throw new DomainException('booking_slot_unavailable');
                    }
                    $locked->update(['status' => 'reserved']);

                    return Booking::query()->create(['learner_id' => $user->id, 'teacher_id' => $locked->teacher_id, 'slot_id' => $locked->id, 'program_id' => $locked->program_id, 'starts_at' => $locked->starts_at, 'ends_at' => $locked->ends_at, 'status' => 'confirmed']);
                });
            }
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                throw ApiException::conflict('booking_slot_unavailable');
            }
            throw $e;
        }

        return response()->json(['data' => $this->serialize($booking)], 201);
    }

    public function cancel(Request $request, string $bookingId): JsonResponse
    {
        if (! ctype_digit($bookingId)) {
            throw ApiException::notFound();
        }

        $v = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $user = $request->user();

        try {
            $booking = ResilientTransaction::run(function () use ($bookingId, $user, $v): Booking {
                $booking = Booking::query()->whereKey((int) $bookingId)->lockForUpdate()->first();
                if ($booking === null) {
                    throw ApiException::notFound();
                }

                if (! $user->isAdmin() && (int) $user->id !== (int) $booking->learner_id && (int) $user->id !== (int) $booking->teacher_id) {
                    throw ApiException::forbidden();
                }

                if (! in_array($booking->status, ['confirmed', 'pending'], true)) {
                    throw new DomainException('booking_cannot_be_cancelled');
                }

                $slot = AvailabilitySlot::query()->whereKey((int) $booking->slot_id)->lockForUpdate()->first();
                $booking->update(['status' => 'cancelled']);
                if ($slot !== null && $slot->status === 'reserved') {
                    $slot->update(['status' => 'open']);
                }

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'booking',
                    'subject_id' => (string) $booking->id,
                    'action' => 'booking.cancelled',
                    'purpose' => 'Booking cancelled via API',
                    'metadata' => ['slot_id' => (int) $booking->slot_id, 'reason' => $v['reason'] ?? null],
                ]);

                return $booking;
            });
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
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

        try {
            $booking = ResilientTransaction::run(function () use ($bookingId, $newSlotId, $user, $v): Booking {
                $booking = Booking::query()->whereKey((int) $bookingId)->lockForUpdate()->first();
                if ($booking === null) {
                    throw ApiException::notFound();
                }

                if (! $user->isAdmin() && (int) $user->id !== (int) $booking->learner_id && (int) $user->id !== (int) $booking->teacher_id) {
                    throw ApiException::forbidden();
                }

                if (! in_array($booking->status, ['confirmed', 'pending'], true)) {
                    throw new DomainException('booking_cannot_be_rescheduled');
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

                $newSlotTaken = Booking::query()
                    ->where('slot_id', $newSlotId)
                    ->where('status', '!=', 'cancelled')
                    ->exists();

                if ($newSlot->status !== 'open' || $newSlotTaken) {
                    throw new DomainException('booking_slot_unavailable');
                }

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
                    'metadata' => ['old_slot_id' => $oldSlotId, 'new_slot_id' => $newSlotId, 'reason' => $v['reason'] ?? null],
                ]);

                return $booking;
            });
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
        }

        return response()->json(['data' => $this->serialize($booking)]);
    }

    /** @return array<string, mixed> */
    private function serialize(Booking $b): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'id' => (int) $b->id, 'learner_id' => (int) $b->learner_id, 'teacher_id' => (int) $b->teacher_id,
            'slot_id' => (int) $b->slot_id, 'program_id' => $b->program_id, 'subscription_id' => $b->subscription_id,
            'starts_at' => DateTimeImmutable::createFromInterface($b->starts_at)->setTimezone($utc)->format(DATE_ATOM),
            'ends_at' => DateTimeImmutable::createFromInterface($b->ends_at)->setTimezone($utc)->format(DATE_ATOM),
            'status' => $b->status, 'meeting_url' => $b->meeting_url,
        ];
    }
}
