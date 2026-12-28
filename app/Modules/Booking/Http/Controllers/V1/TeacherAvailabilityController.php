<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\V1;

use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;
use App\Modules\Booking\Domain\BookingStatus;
use App\Modules\Booking\Domain\DstSafeTimeParser;
use App\Modules\Booking\Infrastructure\Models\AvailabilitySlot;
use App\Modules\Booking\Infrastructure\Models\Booking;
use App\Modules\Teachers\Contracts\PublishedTeacherReader;
use App\Support\Database\ResilientTransaction;
use DateTimeImmutable;
use DateTimeZone;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

final class TeacherAvailabilityController
{
    private const MIN_DURATION_MINUTES = 15;

    private const MAX_DURATION_MINUTES = 480;

    private const MAX_PUBLIC_RANGE_SECONDS = 31 * 86400;

    public function __construct(private readonly TeacherStatusReader $teachers) {}

    public function publicSlots(Request $request, string $teacherId, PublishedTeacherReader $publishedTeachers): JsonResponse
    {
        if (! ctype_digit($teacherId)) {
            throw ApiException::notFound();
        }

        $teacher = $publishedTeachers->findPublishedTeacher((int) $teacherId);
        if ($teacher === null) {
            throw ApiException::notFound();
        }

        $v = $request->validate([
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'program_id' => ['nullable', 'integer', 'min:1'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $timezone = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $displayTz = null;
        if ($timezone !== null) {
            try {
                $displayTz = DstSafeTimeParser::assertValidTimezone($timezone);
            } catch (InvalidArgumentException) {
                $message = __('booking.errors.booking_invalid_timezone');
                throw new ApiException(422, 'VALIDATION_FAILED', $message, null, ['timezone' => [$message]], ['reason' => 'booking_invalid_timezone']);
            }
        }

        $from = isset($v['from']) ? $this->parseSlotTime((string) $v['from'], $timezone, null, 'from') : $now;
        $to = isset($v['to']) ? $this->parseSlotTime((string) $v['to'], $timezone, null, 'to') : $from->modify('+14 days');

        if ($to <= $from) {
            throw ApiException::validation(['to' => [__('booking.validation.invalid_datetime')]]);
        }
        if (($to->getTimestamp() - $from->getTimestamp()) > self::MAX_PUBLIC_RANGE_SECONDS) {
            throw ApiException::validation(['to' => [__('booking.validation.max_query_range')]]);
        }

        $limit = (int) ($v['limit'] ?? 20);
        $effectiveFrom = $from > $now ? $from : $now;

        $rows = AvailabilitySlot::query()
            ->where('teacher_id', (int) $teacherId)
            ->where('status', 'open')
            ->where('starts_at', '>', $now->format('Y-m-d H:i:s'))
            ->where('starts_at', '>=', $effectiveFrom->format('Y-m-d H:i:s'))
            ->where('ends_at', '<=', $to->format('Y-m-d H:i:s'))
            ->when(isset($v['program_id']), fn ($q) => $q->where('program_id', (int) $v['program_id']))
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('bookings')
                    ->whereColumn('bookings.slot_id', 'availability_slots.id')
                    ->where('bookings.status', '!=', BookingStatus::Cancelled->value);
            })
            ->orderBy('starts_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => $rows->map(function (AvailabilitySlot $s) use ($utc, $displayTz): array {
                $startsAt = DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc);
                $endsAt = DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc);
                $row = [
                    'id' => (int) $s->id,
                    'teacher_id' => (int) $s->teacher_id,
                    'program_id' => $s->program_id,
                    'starts_at' => $startsAt->format(DATE_ATOM),
                    'ends_at' => $endsAt->format(DATE_ATOM),
                    'status' => $s->status,
                ];
                if ($displayTz !== null) {
                    $row['display_timezone'] = $displayTz->getName();
                    $row['starts_at_local'] = $startsAt->setTimezone($displayTz)->format(DATE_ATOM);
                    $row['ends_at_local'] = $endsAt->setTimezone($displayTz)->format(DATE_ATOM);
                }

                return $row;
            })->values()->all(),
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user->isTeacher() && ! $user->isAdmin()) {
            throw ApiException::forbidden();
        }

        $v = $request->validate([
            'teacher_id' => ['nullable', 'integer', 'min:1'],
            'from' => ['nullable', 'string'],
            'to' => ['nullable', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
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
        $timezone = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $displayTz = $timezone !== null ? $this->resolveDisplayTimezone($timezone) : null;

        $query = AvailabilitySlot::query()->where('teacher_id', $teacherId);
        if (isset($v['from'])) {
            $query->where('starts_at', '>=', $this->parseSlotTime((string) $v['from'], $timezone, null, 'from')->format('Y-m-d H:i:s'));
        }
        if (isset($v['to'])) {
            $query->where('ends_at', '<=', $this->parseSlotTime((string) $v['to'], $timezone, null, 'to')->format('Y-m-d H:i:s'));
        }

        $total = (clone $query)->count();
        $items = $query->orderBy('starts_at')->orderBy('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (AvailabilitySlot $s): array => $this->serialize($s, $displayTz))->values()->all(),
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
            'starts_at' => ['required', 'string'],
            'ends_at' => ['required', 'string'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'dst_resolution' => ['nullable', 'string', 'max:16'],
            'program_id' => ['nullable', 'integer', 'min:1', 'exists:programs,id'],
            'teacher_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
        ]);

        if (isset($v['teacher_id']) && ! $user->isAdmin() && (int) $v['teacher_id'] !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $teacherId = $user->isAdmin() && isset($v['teacher_id'])
            ? (int) $v['teacher_id']
            : (int) $user->id;

        $timezone = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $dstResolution = isset($v['dst_resolution']) ? (string) $v['dst_resolution'] : null;

        $utc = new DateTimeZone('UTC');
        $startsAt = $this->parseSlotTime((string) $v['starts_at'], $timezone, $dstResolution, 'starts_at');
        $endsAt = $this->parseSlotTime((string) $v['ends_at'], $timezone, $dstResolution, 'ends_at');
        $now = new DateTimeImmutable('now', $utc);

        $this->assertValidInterval($startsAt, $endsAt, $now, 'starts_at', 'ends_at');

        try {
            $slot = ResilientTransaction::run(function () use ($teacherId, $startsAt, $endsAt, $v, $user): AvailabilitySlot {
                // Serialize all availability mutations for this teacher to avoid gap-lock deadlocks.
                $this->lockAndVerifyActiveTeacher($teacherId);

                $startsStr = $startsAt->format('Y-m-d H:i:s');
                $endsStr = $endsAt->format('Y-m-d H:i:s');

                $overlap = AvailabilitySlot::query()
                    ->where('teacher_id', $teacherId)
                    ->where('starts_at', '<', $endsStr)
                    ->where('ends_at', '>', $startsStr)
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
            throw $this->conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                throw $this->conflict('availability_slot_overlap');
            }
            throw $e;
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
                    ->where('status', '!=', BookingStatus::Cancelled->value)
                    ->exists();

                if ($slot->status !== 'open' || $hasActiveBooking) {
                    throw new DomainException('availability_slot_booked');
                }

                if (Booking::query()->where('slot_id', $slot->id)->exists()) {
                    throw new DomainException('availability_slot_has_history');
                }

                $id = (int) $slot->id;
                $teacherId = (int) $slot->teacher_id;
                $slot->delete();

                AuditEvent::query()->create([
                    'actor_id' => $user->id,
                    'subject_type' => 'availability_slot',
                    'subject_id' => (string) $id,
                    'action' => 'availability_slot.deleted',
                    'purpose' => 'Teacher availability slot deleted via API',
                    'metadata' => ['teacher_id' => $teacherId],
                ]);

                return $id;
            });
        } catch (DomainException $e) {
            throw $this->conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1451 || $e->getCode() === '23000') {
                throw $this->conflict('availability_slot_has_history');
            }
            throw $e;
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
            'teacher_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'timezone' => ['nullable', 'string', 'max:64'],
            'dst_resolution' => ['nullable', 'string', 'max:16'],
            'slots' => ['required', 'array', 'min:1', 'max:20'],
            'slots.*.starts_at' => ['required', 'string'],
            'slots.*.ends_at' => ['required', 'string'],
            'slots.*.timezone' => ['nullable', 'string', 'max:64'],
            'slots.*.dst_resolution' => ['nullable', 'string', 'max:16'],
            'slots.*.program_id' => ['nullable', 'integer', 'min:1', 'exists:programs,id'],
        ]);

        if (isset($v['teacher_id']) && ! $user->isAdmin() && (int) $v['teacher_id'] !== (int) $user->id) {
            throw ApiException::forbidden();
        }

        $utc = new DateTimeZone('UTC');
        $now = new DateTimeImmutable('now', $utc);
        $teacherId = $user->isAdmin() && isset($v['teacher_id'])
            ? (int) $v['teacher_id']
            : (int) $user->id;
        $defaultTz = isset($v['timezone']) ? (string) $v['timezone'] : null;
        $defaultDst = isset($v['dst_resolution']) ? (string) $v['dst_resolution'] : null;

        /** @var list<array{starts_at: DateTimeImmutable, ends_at: DateTimeImmutable, program_id: int|null}> $parsed */
        $parsed = [];
        foreach ($v['slots'] as $idx => $item) {
            $tz = isset($item['timezone']) ? (string) $item['timezone'] : $defaultTz;
            $dst = isset($item['dst_resolution']) ? (string) $item['dst_resolution'] : $defaultDst;
            $startsAt = $this->parseSlotTime((string) $item['starts_at'], $tz, $dst, "slots.{$idx}.starts_at");
            $endsAt = $this->parseSlotTime((string) $item['ends_at'], $tz, $dst, "slots.{$idx}.ends_at");
            $this->assertValidInterval($startsAt, $endsAt, $now, "slots.{$idx}.starts_at", "slots.{$idx}.ends_at");

            $parsed[] = [
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
                'program_id' => isset($item['program_id']) ? (int) $item['program_id'] : null,
            ];
        }

        try {
            $created = ResilientTransaction::run(function () use ($parsed, $teacherId, $user): array {
                $this->lockAndVerifyActiveTeacher($teacherId);

                $out = [];
                foreach ($parsed as $item) {
                    $startsStr = $item['starts_at']->format('Y-m-d H:i:s');
                    $endsStr = $item['ends_at']->format('Y-m-d H:i:s');

                    $overlap = AvailabilitySlot::query()
                        ->where('teacher_id', $teacherId)
                        ->where('starts_at', '<', $endsStr)
                        ->where('ends_at', '>', $startsStr)
                        ->exists();

                    if ($overlap) {
                        throw new DomainException('availability_slot_overlap');
                    }

                    $slot = AvailabilitySlot::query()->create([
                        'teacher_id' => $teacherId,
                        'program_id' => $item['program_id'],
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
            throw $this->conflict($e->getMessage());
        } catch (QueryException $e) {
            if ((int) ($e->errorInfo[1] ?? 0) === 1062 || $e->getCode() === '23000') {
                throw $this->conflict('availability_slot_overlap');
            }
            throw $e;
        }

        return response()->json(['data' => array_map(fn (AvailabilitySlot $s): array => $this->serialize($s), $created)]);
    }

    private function lockAndVerifyActiveTeacher(int $teacherId): void
    {
        if (! $this->teachers->lockAndVerifyActiveTeacher($teacherId)) {
            throw ApiException::validation(['teacher_id' => [__('booking.validation.invalid_teacher')]]);
        }
    }

    private function assertValidInterval(
        DateTimeImmutable $startsAt,
        DateTimeImmutable $endsAt,
        DateTimeImmutable $now,
        string $startField,
        string $endField,
    ): void {
        if ($startsAt <= $now || $endsAt <= $startsAt) {
            $message = $startsAt <= $now
                ? __('booking.validation.slot_must_be_future')
                : __('booking.validation.slot_end_after_start');
            throw ApiException::validation([$startField => [$message]]);
        }

        $durationMinutes = ($endsAt->getTimestamp() - $startsAt->getTimestamp()) / 60;
        if ($durationMinutes < self::MIN_DURATION_MINUTES || $durationMinutes > self::MAX_DURATION_MINUTES) {
            throw ApiException::validation([
                $endField => [__('booking.validation.slot_duration_range', [
                    'min' => self::MIN_DURATION_MINUTES,
                    'max' => self::MAX_DURATION_MINUTES,
                ])],
            ]);
        }
    }

    private function parseSlotTime(string $value, ?string $timezone, ?string $dstResolution, string $field): DateTimeImmutable
    {
        $offeredOffsets = null;
        try {
            return DstSafeTimeParser::parseToUtc($value, $timezone, $dstResolution, $offeredOffsets);
        } catch (InvalidArgumentException $e) {
            $code = $e->getMessage();
            $targetField = $code === 'booking_invalid_timezone'
                ? 'timezone'
                : ($code === 'dst_resolution_invalid' ? 'dst_resolution' : $field);
            $errorKey = 'booking.errors.'.$code;
            $validationKey = 'booking.validation.'.$code;
            $message = __($errorKey);
            if ($message === $errorKey) {
                $message = __($validationKey);
            }
            if ($message === $validationKey) {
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

    /** @return array<string, mixed> */
    private function serialize(AvailabilitySlot $s, ?DateTimeZone $displayTz = null): array
    {
        $utc = new DateTimeZone('UTC');
        $startsAt = DateTimeImmutable::createFromInterface($s->starts_at)->setTimezone($utc);
        $endsAt = DateTimeImmutable::createFromInterface($s->ends_at)->setTimezone($utc);

        $data = [
            'id' => (int) $s->id,
            'teacher_id' => (int) $s->teacher_id,
            'program_id' => $s->program_id,
            'starts_at' => $startsAt->format(DATE_ATOM),
            'ends_at' => $endsAt->format(DATE_ATOM),
            'status' => $s->status,
        ];

        if ($displayTz !== null) {
            $data['display_timezone'] = $displayTz->getName();
            $data['starts_at_local'] = $startsAt->setTimezone($displayTz)->format(DATE_ATOM);
            $data['ends_at_local'] = $endsAt->setTimezone($displayTz)->format(DATE_ATOM);
        }

        return $data;
    }
}
