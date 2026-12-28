<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Modules\Payments\Domain\SubscriptionState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateAdminSubscriptionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => [
                'sometimes',
                'string',
                Rule::in([
                    SubscriptionState::Active->value,
                    SubscriptionState::RenewalDue->value,
                    SubscriptionState::Suspended->value,
                    SubscriptionState::Cancelled->value,
                    SubscriptionState::Expired->value,
                ]),
            ],
            'credits_delta' => ['sometimes', 'integer', 'min:-50', 'max:50'],
            'reason' => ['sometimes', 'string', 'max:500'],
            'purpose' => ['sometimes', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->has('status') && ! $this->has('credits_delta')) {
                $validator->errors()->add('status', __('admin.at_least_one_field_required'));
            }
        });
    }
}
