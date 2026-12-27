<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\InAppNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $v = $request->validate([
            'unread_only' => ['nullable', 'boolean'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $page = (int) ($v['page'] ?? 1);
        $perPage = (int) ($v['per_page'] ?? 20);
        $query = InAppNotification::query()->where('user_id', $request->user()->id);
        if (! empty($v['unread_only'])) {
            $query->whereNull('read_at');
        }

        $total = (clone $query)->count();
        $items = $query->orderByDesc('id')->forPage($page, $perPage)->get();

        return response()->json([
            'data' => $items->map(fn (InAppNotification $n): array => $this->serialize($n))->values()->all(),
            'meta' => [
                'total' => $total,
                'unread_count' => InAppNotification::query()->where('user_id', $request->user()->id)->whereNull('read_at')->count(),
                'per_page' => $perPage,
                'current_page' => $page,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }

    public function markRead(Request $request, string $notificationId): JsonResponse
    {
        if (! ctype_digit($notificationId)) {
            throw ApiException::notFound();
        }

        $n = InAppNotification::query()->whereKey((int) $notificationId)->first();
        if ($n === null) {
            throw ApiException::notFound();
        }
        if ((int) $n->user_id !== (int) $request->user()->id) {
            throw ApiException::forbidden();
        }

        if ($n->read_at === null) {
            $n->update(['read_at' => now()->utc()]);
        }

        return response()->json(['data' => $this->serialize($n)]);
    }

    public function markBulkRead(Request $request): JsonResponse
    {
        $v = $request->validate([
            'ids' => ['nullable', 'array', 'max:100'],
            'ids.*' => ['integer', 'min:1'],
        ]);

        $userId = (int) $request->user()->id;
        $query = InAppNotification::query()->where('user_id', $userId)->whereNull('read_at');
        if (! empty($v['ids'])) {
            $query->whereIn('id', $v['ids']);
        }

        $marked = $query->update(['read_at' => now()->utc()]);
        $unread = InAppNotification::query()->where('user_id', $userId)->whereNull('read_at')->count();

        return response()->json(['data' => ['marked_count' => (int) $marked, 'unread_count' => (int) $unread]]);
    }

    /** @return array<string, mixed> */
    private function serialize(InAppNotification $n): array
    {
        return [
            'id' => (int) $n->id,
            'type' => $n->type,
            'title_ar' => $n->title_ar,
            'title_en' => $n->title_en,
            'body_ar' => $n->body_ar,
            'body_en' => $n->body_en,
            'data' => $n->data,
            'read_at' => $n->read_at?->toIso8601String(),
            'created_at' => $n->created_at?->toIso8601String(),
        ];
    }
}
