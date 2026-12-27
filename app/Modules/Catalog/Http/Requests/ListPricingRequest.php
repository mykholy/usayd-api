<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class ListPricingRequest extends FormRequest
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
            'market' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'program_slug' => ['nullable', 'string', 'max:128', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]*$/'],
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

    public function marketCode(): ?string
    {
        $value = $this->validated('market');

        return is_string($value) && $value !== '' ? $value : null;
    }

    public function programSlug(): ?string
    {
        $value = $this->validated('program_slug');

        return is_string($value) && $value !== '' ? $value : null;
    }
}
