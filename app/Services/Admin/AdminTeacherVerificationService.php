<?php

declare(strict_types=1);

namespace App\Services\Admin;

use App\Enums\UserRole;
use App\Exceptions\ApiException;
use App\Models\AuditEvent;
use App\Models\User;
use App\Modules\Teachers\Infrastructure\Models\TeacherProfile;
use App\Support\Database\ResilientTransaction;

final class AdminTeacherVerificationService
{
    /** @return array<string, mixed> */
    public function verify(User $actor, string $teacherId, string $purpose): array
    {
        if (! ctype_digit($teacherId)) {
            throw ApiException::notFound();
        }

        return ResilientTransaction::run(function () use ($actor, $teacherId, $purpose): array {
            $profile = TeacherProfile::query()->whereKey((int) $teacherId)->lockForUpdate()->first();
            if ($profile === null) {
                throw ApiException::notFound();
            }

            $backingUser = User::query()->whereKey($profile->user_id)->first();
            $roleValue = $backingUser?->role instanceof UserRole ? $backingUser->role->value : (string) ($backingUser?->role ?? '');
            if ($backingUser === null || $roleValue !== UserRole::TEACHER->value || $backingUser->status !== 'active') {
                throw ApiException::conflict(__('admin.teacher_user_ineligible'));
            }

            $previousVerifiedAt = $profile->verified_at?->toIso8601String();
            $now = now()->utc();
            $profile->verified_at = $now;
            $profile->save();

            AuditEvent::query()->create([
                'actor_id' => $actor->id,
                'subject_type' => 'teacher_profile',
                'subject_id' => (string) $profile->id,
                'action' => 'admin.teacher.verified',
                'purpose' => $purpose,
                'metadata' => [
                    'user_id' => $profile->user_id,
                    'from_verified_at' => $previousVerifiedAt,
                    'to_verified_at' => $now->toIso8601String(),
                    'is_published' => (bool) $profile->is_published,
                    'user_status' => $backingUser->status,
                ],
            ]);

            return $this->serialize($profile->fresh(), $backingUser->status);
        });
    }

    /** @return array<string, mixed> */
    public function revokeVerification(User $actor, string $teacherId, string $purpose): array
    {
        if (! ctype_digit($teacherId)) {
            throw ApiException::notFound();
        }

        return ResilientTransaction::run(function () use ($actor, $teacherId, $purpose): array {
            $profile = TeacherProfile::query()->whereKey((int) $teacherId)->lockForUpdate()->first();
            if ($profile === null) {
                throw ApiException::notFound();
            }

            $backingUser = User::query()->whereKey($profile->user_id)->first();
            $previousVerifiedAt = $profile->verified_at?->toIso8601String();
            $profile->verified_at = null;
            $profile->save();

            AuditEvent::query()->create([
                'actor_id' => $actor->id,
                'subject_type' => 'teacher_profile',
                'subject_id' => (string) $profile->id,
                'action' => 'admin.teacher.verification_revoked',
                'purpose' => $purpose,
                'metadata' => [
                    'user_id' => $profile->user_id,
                    'from_verified_at' => $previousVerifiedAt,
                    'to_verified_at' => null,
                    'is_published' => (bool) $profile->is_published,
                    'user_status' => $backingUser?->status,
                ],
            ]);

            return $this->serialize($profile->fresh(), $backingUser?->status);
        });
    }

    /** @return array<string, mixed> */
    public function serialize(TeacherProfile $profile, ?string $userStatus): array
    {
        return $profile->toArray() + [
            'is_verified' => $profile->verified_at !== null,
            'user_status' => $userStatus,
        ];
    }
}
