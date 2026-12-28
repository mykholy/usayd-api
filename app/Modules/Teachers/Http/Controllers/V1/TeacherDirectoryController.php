<?php

declare(strict_types=1);

namespace App\Modules\Teachers\Http\Controllers\V1;

use App\Modules\Teachers\Contracts\PublishedTeacherReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TeacherDirectoryController
{
    public function __construct(private readonly PublishedTeacherReader $teachers) {}

    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'language' => ['nullable', 'string', 'max:16'],
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $result = $this->teachers->listPublishedTeachers(
            isset($v['language']) ? (string) $v['language'] : null,
            isset($v['q']) ? (string) $v['q'] : null,
            $page,
            $perPage,
        );

        return response()->json([
            'data' => $result['items'],
            'meta' => [
                'total' => $result['total'],
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($result['total'] / $perPage)),
            ],
        ]);
    }
}
