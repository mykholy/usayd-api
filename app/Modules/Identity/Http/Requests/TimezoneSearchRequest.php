<?php

declare(strict_types=1);

namespace App\Modules\Identity\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class TimezoneSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:100', 'prohibits:q'],
            'q' => ['nullable', 'string', 'max:100', 'prohibits:search'],
            'country' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/D'],
        ];
    }

    public function searchTerm(): ?string
    {
        return $this->validated('search') ?? $this->validated('q');
    }
}
