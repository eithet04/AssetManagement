<?php

namespace App\Http\Requests\Operations;

use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReviewAssetRequestForm extends FormRequest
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
        $decision = $this->input('decision');

        return [
            'decision' => ['required', Rule::in(['approve', 'cancel'])],
            'asset_id' => [Rule::requiredIf($decision === 'approve'), Rule::prohibitedIf($decision !== 'approve'), 'nullable', 'integer', 'exists:assets,id'],
            'reviewer_remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'cancellation_reason' => [Rule::requiredIf($decision === 'cancel'), Rule::prohibitedIf($decision !== 'cancel'), 'nullable', 'string', 'min:5', 'max:5000'],
        ];
    }
}
