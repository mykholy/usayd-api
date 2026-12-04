<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Controllers\V1;

use App\Modules\Identity\Application\Queries\ListTimezones;
use App\Modules\Identity\Http\Requests\TimezoneSearchRequest;
use DateTimeImmutable;
use Illuminate\Http\JsonResponse;

final class TimezoneController
{
    public function __invoke(TimezoneSearchRequest $request, ListTimezones $query): JsonResponse
    {
        return response()->json([
            'data' => $query->execute($request->searchTerm(), $request->validated('country'), new DateTimeImmutable),
        ]);
    }
}
