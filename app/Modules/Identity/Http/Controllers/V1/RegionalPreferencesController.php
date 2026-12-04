<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\V1;

use App\Modules\Identity\Http\Resources\RegionalPreferencesResource;
use Illuminate\Http\Request;

final class RegionalPreferencesController
{
    public function __invoke(Request $request): RegionalPreferencesResource
    {
        return new RegionalPreferencesResource($request->user());
    }
}
