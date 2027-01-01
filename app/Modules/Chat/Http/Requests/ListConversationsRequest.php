<?php

declare(strict_types=1);

namespace App\Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListConversationsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'filter' => ['nullable', 'string', 'in:all,unread,pinned'],
            'search' => ['nullable', 'string', 'max:100'],
            'cursor' => ['nullable', 'string', 'regex:/^[0-9]+$/'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
    }
}
