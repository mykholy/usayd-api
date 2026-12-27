<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TeacherAvailabilityController
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }

        $v = $request->validate([
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        if (isset($v['teacher_id']) && ! $user->isAdmin() && (int) $v['teacher_id'] !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $teacherId = $user->isAdmin() && isset($v['teacher_id'])
            ? (int) $v['teacher_id']
            : (int) $user->id;

        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $utc = new DateTimeZone('UTC');

        $query = AvailabilitySlot::query()->where('teacher_id', $teacherId);
        if (isset($v['from'])) {
            $query->where('starts_at', '>=', (new DateTimeImmutable($v['from']))->setTimezone($utc)->format('Y-m-d H:i:s'));
        }
        if (isset($v['to'])) {
            $query->where('ends_at', '<=', (new DateTimeImmutable($v['to']))->setTimezone($utc)->format('Y-m-d H:i:s'));
        }

        $total = (clone $query)->count();
        $items = $query->orderBy('starts_at')->orderBy('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (AvailabilitySlot $s): array => $this->serialize($s))->values()->all(),
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }

        $v = $request->validate([
            'starts_at' => ['required', 'date'],
            'ends_at' => ['required', 'date', 'after:starts_at'],
            'program_id' => ['nullable', 'integer', 'min:1', 'exists:programs,id'],
            'teacher_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
        ]);

        if (isset($v['teacher_id']) && ! $user->isAdmin() && (int) $v['teacher_id'] !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $teacherId = $user->isAdmin() && isset($v['teacher_id'])
            ? (int) $v['teacher_id']
            : (int) $user->id;

        $utc = new DateTimeZone('UTC');
        $startsAt = (new DateTimeImmutable($v['starts_at']))->setTimezone($utc);
        $endsAt = (new DateTimeImmutable($v['ends_at']))->setTimezone($utc);
        $now = new DateTimeImmutable('now', $utc);

        if ($startsAt <= $now) {
            throw ApiException::validation(['starts_at' => ['Availability slot must start in the future.']]);
        }

        try {
            $slot = ResilientTransaction::run(function () use ($teacherId, $startsAt, $endsAt, $v, $user): AvailabilitySlot {
                $startsStr = $startsAt->format('Y-m-d H:i:s');
                $endsStr = $endsAt->format('Y-m-d H:i:s');

                $overlap = AvailabilitySlot::query()
                    ->where('teacher_id', $teacherId)
                    ->where('starts_at', '<', $endsStr)
                    ->where('ends_at', '>', $startsStr)
                    ->lockForUpdate()
                    ->exists();

                if ($overlap) {
                    throw new DomainException('availability_slot_overlap');
                }

                $created = AvailabilitySlot::query()->create([
                    'teacher_id' => $teacherId,
                    'program_id' => isset($v['program_id']) ? (int) $v['program_id'] : null,
                    'starts_at' => $startsStr,
                    'ends_at' => $endsStr,
                    'status' => 'open',
                ]);

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'availability_slot',
                    'subject_id' => (string) $created->id,
                    'action' => 'availability_slot.created',
                    'purpose' => 'Teacher availability slot created via API',
                    'metadata' => ['teacher_id' => $teacherId, 'starts_at' => $startsStr, 'ends_at' => $endsStr],
                ]);

                return $created;
            });
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
        }

        return response()->json(['data' => $this->serialize($slot)], 201);
    }

    public function destroy(Request $request, string $slotId): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }
        if (! ctype_digit($slotId)) {
            throw ApiException::notFound();
        }

        try {
            $deletedId = ResilientTransaction::run(function () use ($slotId, $user): int {
                $slot = AvailabilitySlot::query()->whereKey((int) $slotId)->lockForUpdate()->first();
                if ($slot === null) {
                    throw ApiException::notFound();
                }

                if (! $user->isAdmin() && (int) $slot->teacher_id !== (int) $user->id) {
                    throw ApiException::forbidden();
                }

                $hasActiveBooking = Booking::query()
                    ->where('slot_id', $slot->id)
                    ->where('status', '!=', 'cancelled')
                    ->exists();

                if ($slot->status !== 'open' || $hasActiveBooking) {
                    throw new DomainException('availability_slot_booked');
                }

                $id = (int) $slot->id;
                $slot->delete();

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'availability_slot',
                    'subject_id' => (string) $id,
                    'action' => 'availability_slot.deleted',
                    'purpose' => 'Teacher availability slot deleted via API',
                    'metadata' => ['teacher_id' => (int) $slot->teacher_id],
                ]);

                return $id;
            });
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
        }

        return response()->json(['data' => ['deleted' => true, 'id' => $deletedId]]);
    }

    public function replaceOrAdd(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }

        $v = $request->validate([
            'slots' => ['required', 'array', 'min:1', 'max:20'],
            'slots.*.starts_at' => ['required', 'date'],
            'slots.*.ends_at' => ['required', 'date'],
            'slots.*.program_id' => ['nullable', 'integer', 'min:1', 'exists:programs,id'],
        ]);

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $teacherId = (int) $user->id;

        try {
            $created = ResilientTransaction::run(function () use ($v, $utc, $now, $teacherId, $user): array {
                $out = [];
                foreach ($v['slots'] as $idx => $item) {
                    $startsAt = (new DateTimeImmutable((string) $item['starts_at']))->setTimezone($utc);
                    $endsAt = (new DateTimeImmutable((string) $item['ends_at']))->setTimezone($utc);
                    if ($startsAt <= $now || $endsAt <= $startsAt) {
                        throw ApiException::validation(["slots.{$idx}.starts_at" => ['Each slot must start in the future and end after it starts.']]);
                    }

                    $startsStr = $startsAt->format('Y-m-d H:i:s');
                    $endsStr = $endsAt->format('Y-m-d H:i:s');
                    $overlap = AvailabilitySlot::query()
                        ->where('teacher_id', $teacherId)
                        ->where('starts_at', '<', $endsStr)
                        ->where('ends_at', '>', $startsStr)
                        ->lockForUpdate()
                        ->exists();

                    if ($overlap) {
                        throw new DomainException('availability_slot_overlap');
                    }

                    $slot = AvailabilitySlot::query()->create([
                        'teacher_id' => $teacherId,
                        'program_id' => isset($item['program_id']) ? (int) $item['program_id'] : null,
                        'starts_at' => $startsStr,
                        'ends_at' => $endsStr,
                        'status' => 'open',
                    ]);

                    AuditEvent::query()->create([
                        'actor_id' => $user->id,
                        'subject_type' => 'availability_slot',
                        'subject_id' => (string) $slot->id,
                        'action' => 'availability_slot.created',
                        'purpose' => 'Teacher availability batch upsert via alias API',
                        'metadata' => ['teacher_id' => $teacherId, 'starts_at' => $startsStr, 'ends_at' => $endsStr],
                    ]);

                    $out[] = $slot;
                }

                return $out;
            });
        } catch (DomainException $e) {
            throw ApiException::conflict($e->getMessage());
        }

        return response()->json(['data' => array_map(fn (AvailabilitySlot $s): array => $this->serialize($s), $created)]);
    }

    /** @return array<string, mixed> */
    private function serialize(AvailabilitySlot $s): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'id' => (int) $s->id,
            'teacher_id' => (int) $s->teacher_id,
            'program_id' => $s->program_id,
            'starts_at' => DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc)->format(DATE_ATOM),
            'ends_at' => DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc)->format(DATE_ATOM),
            'status' => $s->status,
        ];
    }
}
