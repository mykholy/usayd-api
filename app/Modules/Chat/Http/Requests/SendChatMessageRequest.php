<?php

declare(strict_types=1);

namespace App\Modules\Chat\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class SendChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'client_id' => ['required', 'string', 'min:1', 'max:128'],
            'type' => ['required', 'string', 'max:32'],
            'body' => ['nullable', 'string', 'max:2000'],
            'payload' => ['nullable', 'array'],
            'payload.surah' => ['nullable', 'integer', 'min:1', 'max:114'],
            'payload.from_ayah' => ['nullable', 'integer', 'min:1'],
            'payload.to_ayah' => ['nullable', 'integer', 'min:1'],
            'payload.submission_id' => ['nullable', 'integer', 'min:1'],
            'payload.task_id' => ['nullable', 'integer', 'min:1'],
            'payload.report_id' => ['nullable', 'integer', 'min:1'],
            'payload.lesson_id' => ['nullable', 'integer', 'min:1'],
            'reply_to_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
