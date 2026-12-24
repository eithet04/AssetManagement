<?php

namespace App\Http\Requests\Disposals;

use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreDisposalRequest extends FormRequest
{
    public function authorize(): bool
    {
        return in_array($this->user()?->role?->slug, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset_id' => ['required', 'exists:assets,id'],
            'disposal_reason_id' => ['required_without:reason', 'nullable', 'integer', Rule::exists('disposal_reasons', 'id')->where('is_active', true)],
            'reason' => ['required_without:disposal_reason_id', 'nullable', 'string', 'max:5000'],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'disposal_method_id' => ['required_without:method', 'nullable', 'integer', Rule::exists('disposal_methods', 'id')->where('is_active', true)],
            'method' => ['required_without:disposal_method_id', 'nullable', 'string', 'max:255'],
            'disposed_at' => ['required', 'date', 'before_or_equal:today'],
            'confirm' => ['accepted'],
        ];
    }
}
