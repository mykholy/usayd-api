<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class LocaleQueryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'locale' => ['nullable', 'string', 'in:ar,en'],
        ];
    }

    public function resolvedLocale(): string
    {
        $queryLocale = $this->validated('locale');
        if (is_string($queryLocale) && in_array($queryLocale, ['ar', 'en'], true)) {
            return $queryLocale;
        }

        return (string) ($this->attributes->get('api_locale') ?? app()->getLocale() ?: 'ar');
    }
}
