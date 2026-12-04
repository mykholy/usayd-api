<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class RegionalPreferencesResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'locale' => in_array($this->resource->locale, ['ar', 'en'], true) ? $this->resource->locale : 'ar',
            'country_selected' => (string) ($this->resource->country ?? config('identity.registration_country')),
            'timezone_id' => (string) ($this->resource->timezone ?? config('identity.registration_timezone')),
        ];
    }
}
