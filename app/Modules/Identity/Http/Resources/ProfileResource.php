<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $this->resource;

        return [
            'id' => (string) $user->id,
            'name' => (string) $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'locale' => in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar',
            'country' => (string) ($user->country ?? config('identity.registration_country')),
            'timezone' => (string) ($user->timezone ?? config('identity.registration_timezone')),
            'status' => (string) ($user->status ?? 'active'),
            'role' => (string) ($user->role ?? 'learner'),
            'roles' => [(string) ($user->role ?? 'learner')],
            'is_minor' => false,
            'verification_status' => $user->status === 'active'
                ? ($user->email_verified_at !== null ? 'verified' : 'pending')
                : ((string) ($user->status ?? 'pending')),
        ];
    }
}
