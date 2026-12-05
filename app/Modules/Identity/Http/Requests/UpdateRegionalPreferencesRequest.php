<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class UpdateRegionalPreferencesRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function validationData(): array
    {
        return [
            'preferences' => $this->isJson() ? $this->json()->all() : null,
            'idempotency_key' => $this->header('Idempotency-Key'),
        ];
    }

    public function rules(): array
    {
        return [
            'preferences' => ['required', 'array:locale,timezone_id', 'min:1'],
            'preferences.locale' => ['sometimes', 'required', 'string', 'in:ar,en'],
            'preferences.timezone_id' => ['sometimes', 'required', 'string', 'max:64', 'timezone'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:128', 'regex:/^[!-~]+$/D'],
        ];
    }
}
