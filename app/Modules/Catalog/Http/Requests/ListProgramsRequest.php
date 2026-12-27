<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Http\Requests;

use App\Modules\Catalog\Application\Queries\ListPublishedPrograms;
use Illuminate\Foundation\Http\FormRequest;

final class ListProgramsRequest extends FormRequest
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
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.ListPublishedPrograms::MAX_PER_PAGE],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.ListPublishedPrograms::MAX_PER_PAGE],
            'level' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:100'],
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

    public function pageNumber(): int
    {
        return (int) ($this->validated('page') ?? 1);
    }

    public function perPageCount(): int
    {
        $perPage = $this->validated('per_page') ?? $this->validated('limit');

        return $perPage !== null ? (int) $perPage : ListPublishedPrograms::DEFAULT_PER_PAGE;
    }

    public function levelFilter(): ?string
    {
        $value = $this->validated('level');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    public function searchTerm(): ?string
    {
        $value = $this->validated('q');

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
