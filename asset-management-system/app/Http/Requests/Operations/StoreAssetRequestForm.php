<?php

namespace App\Http\Requests\Operations;

use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAssetRequestForm extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role?->slug, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'business_reason' => ['required', 'string', 'min:10', 'max:3500'],
            'requested_asset' => ['nullable', 'string', 'max:255'],
            'additional_remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
