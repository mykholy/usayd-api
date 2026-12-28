<?php

declare(strict_types=1);

namespace App\Http\Requests\Api\V1\Admin;

use App\Enums\UserRole;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class UpdateAdminUserRequest extends FormRequest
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
            'status' => ['sometimes', 'string', Rule::in(['active', 'suspended', 'pending'])],
            'role' => ['sometimes', 'string', Rule::in(UserRole::values())],
            'reason' => ['sometimes', 'string', 'max:500'],
            'purpose' => ['sometimes', 'string', 'max:500'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->has('status') && ! $this->has('role')) {
                $validator->errors()->add('status', __('admin.at_least_one_field_required'));
            }
        });
    }
}
