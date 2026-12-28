<?php

declare(strict_types=1);

namespace App\Modules\Booking\Infrastructure\Persistence;

use App\Models\User;
use App\Modules\Booking\Application\Ports\TeacherStatusReader;

/**
 * Transitional adapter backed by the shared User model until Identity publishes a status Contract.
 */
final class EloquentTeacherStatusReader implements TeacherStatusReader
{
    public function isActiveTeacher(int $teacherId): bool
    {
        return User::query()
            ->whereKey($teacherId)
            ->where('role', 'teacher')
            ->where('status', 'active')
            ->exists();
    }

    public function lockAndVerifyActiveTeacher(int $teacherId): bool
    {
        $teacher = User::query()
            ->whereKey($teacherId)
            ->lockForUpdate()
            ->first(['id', 'role', 'status']);

        return $teacher !== null
            && $teacher->role === 'teacher'
            && $teacher->status === 'active';
    }

    public function filterActiveTeacherIds(array $teacherIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $teacherIds), static fn (int $id): bool => $id > 0)));
        if ($ids === []) {
            return [];
        }

        return User::query()
            ->whereIn('id', $ids)
            ->where('role', 'teacher')
            ->where('status', 'active')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }
}
