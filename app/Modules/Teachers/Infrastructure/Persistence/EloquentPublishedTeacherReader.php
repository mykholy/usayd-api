<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Infrastructure\Persistence;

use App\Models\User;
use App\Modules\Teachers\Contracts\PublishedTeacherReader;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;

final class EloquentPublishedTeacherReader implements PublishedTeacherReader
{
    public function findPublishedTeacher(int $userId): ?array
    {
        if ($userId < 1) {
            return null;
        }

        $isActive = User::query()
            ->whereKey($userId)
            ->where('role', 'teacher')
            ->where('status', 'active')
            ->exists();

        if (! $isActive) {
            return null;
        }

        $profile = TeacherProfile::query()
            ->where('user_id', $userId)
            ->where('is_published', true)
            ->whereNotNull('verified_at')
            ->first();

        return $profile !== null ? $this->serialize($profile) : null;
    }

    public function listPublishedTeachers(?string $language, ?string $search, int $page, int $perPage): array
    {
        $activeIds = User::query()
            ->where('role', 'teacher')
            ->where('status', 'active')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        if ($activeIds === []) {
            return ['items' => [], 'total' => 0];
        }

        $query = TeacherProfile::query()
            ->whereIn('user_id', $activeIds)
            ->where('is_published', true)
            ->whereNotNull('verified_at');

        if ($language !== null && trim($language) !== '') {
            $query->whereJsonContains('languages', strtolower(trim($language)));
        }

        if ($search !== null && trim($search) !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($search));
            $pattern = "%{$escaped}%";
            $query->where(static function ($q) use ($pattern): void {
                $q->where('display_name_ar', 'like', $pattern)
                    ->orWhere('display_name_en', 'like', $pattern);
            });
        }

        $total = (clone $query)->count();
        $rows = $query
            ->orderBy('display_name_en')
            ->orderBy('user_id')
            ->forPage($page, $perPage)
            ->get();

        return [
            'items' => $rows->map(fn (TeacherProfile $p): array => $this->serialize($p))->values()->all(),
            'total' => $total,
        ];
    }

    /**
     * @return array{id: int, display_name_ar: string, display_name_en: string, bio_ar: string|null, bio_en: string|null, languages: list<string>, is_verified: bool}
     */
    private function serialize(TeacherProfile $p): array
    {
        $languages = is_array($p->languages)
            ? array_values(array_map(static fn ($l): string => (string) $l, $p->languages))
            : [];

        return [
            'id' => (int) $p->user_id,
            'display_name_ar' => (string) $p->display_name_ar,
            'display_name_en' => (string) $p->display_name_en,
            'bio_ar' => $p->bio_ar !== null ? (string) $p->bio_ar : null,
            'bio_en' => $p->bio_en !== null ? (string) $p->bio_en : null,
            'languages' => $languages,
            'is_verified' => $p->verified_at !== null,
        ];
    }
}
