<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreateCheckoutQuoteRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, string>> */
    public function rules(): array
    {
        return [
            'plan_code' => ['required', 'string', 'max:64'],
            'market_code' => ['nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            // Backward compatibility: optional explicit 0 is tolerated; any non-zero client override is rejected.
            'discount_minor' => ['nullable', 'integer', 'in:0'],
            'tax_minor' => ['nullable', 'integer', 'in:0'],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'discount_minor.in' => __('payments.quote_overrides_prohibited'),
            'tax_minor.in' => __('payments.quote_overrides_prohibited'),
        ];
    }
}
