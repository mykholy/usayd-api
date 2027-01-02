<?php

declare(strict_types=1);

namespace App\Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateConversationPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'pinned' => ['nullable', 'boolean'],
            'muted_until' => ['nullable', 'date'],
            'last_read_seq' => ['nullable', 'integer', 'min:0'],
        ];
    }
}
