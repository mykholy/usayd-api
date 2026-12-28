<?php

declare(strict_types=1);

namespace App\Modules\Booking\Application\Ports;

interface TeacherStatusReader
{
    public function isActiveTeacher(int $teacherId): bool;

    /**
     * Acquire a row lock on the teacher account inside the active DB transaction
     * and return true only when the account exists, has role=teacher, and status=active.
     */
    public function lockAndVerifyActiveTeacher(int $teacherId): bool;

    /**
     * Filter a list of candidate teacher IDs down to active teacher accounts.
     *
     * @param  list<int>  $teacherIds
     * @return list<int>
     */
    public function filterActiveTeacherIds(array $teacherIds): array;
}
