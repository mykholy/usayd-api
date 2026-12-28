<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class CreateCheckoutRequest extends FormRequest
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
            'provider' => ['nullable', 'string', 'in:sandbox'],
            'amount_minor' => ['prohibited'],
            'currency_code' => ['prohibited'],
        ];
    }
}
