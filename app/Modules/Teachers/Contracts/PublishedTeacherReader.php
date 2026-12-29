<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Contracts;

interface PublishedTeacherReader
{
    /**
     * Find a single publicly visible, verified, active teacher by account user_id.
     * Returns strictly privacy-minimized public profile fields (no email, phone, or internal timestamps).
     *
     * @return array{id: int, display_name_ar: string, display_name_en: string, bio_ar: string|null, bio_en: string|null, languages: list<string>, is_verified: bool}|null
     */
    public function findPublishedTeacher(int $userId): ?array;

    /**
     * List publicly visible, verified, active teachers with optional language and name filters.
     *
     * @return array{items: list<array{id: int, display_name_ar: string, display_name_en: string, bio_ar: string|null, bio_en: string|null, languages: list<string>, is_verified: bool}>, total: int}
     */
    public function listPublishedTeachers(?string $language, ?string $search, int $page, int $perPage): array;
}
