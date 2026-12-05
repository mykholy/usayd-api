<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\V1;

use App\Modules\Identity\Application\Actions\UpdateRegionalPreferences;
use App\Modules\Identity\Http\Requests\UpdateRegionalPreferencesRequest;
use App\Modules\Identity\Http\Resources\RegionalPreferencesResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class RegionalPreferencesController
{
    public function __invoke(Request $request): RegionalPreferencesResource
    {
        return new RegionalPreferencesResource($request->user());
    }

    public function update(UpdateRegionalPreferencesRequest $request, UpdateRegionalPreferences $action): JsonResponse
    {
        return response()->json([
            'data' => $action->execute(
                (int) $request->user()->id,
                $request->validated('preferences.locale'),
                $request->validated('preferences.timezone_id'),
            ),
        ]);
    }
}
