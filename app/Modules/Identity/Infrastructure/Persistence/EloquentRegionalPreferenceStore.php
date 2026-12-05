<?php

declare(strict_types=1);

namespace App\Modules\Identity\Infrastructure\Persistence;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Modules\Identity\Application\Ports\RegionalPreferenceStore;

final class EloquentRegionalPreferenceStore implements RegionalPreferenceStore
{
    public function update(int $accountId, ?string $locale, ?string $timezone): array
    {
        $user = User::query()->lockForUpdate()->findOrFail($accountId);
        if ($user->status !== 'active') {
            throw ApiException::forbidden();
        }

        if ($locale !== null) {
            $user->locale = $locale;
        }
        if ($timezone !== null) {
            $user->timezone = $timezone;
        }
        $user->save();

        return [
            'locale' => in_array($user->locale, ['ar', 'en'], true) ? $user->locale : 'ar',
            'country_selected' => (string) ($user->country ?? config('identity.registration_country')),
            'timezone_id' => (string) ($user->timezone ?? config('identity.registration_timezone')),
        ];
    }
}
