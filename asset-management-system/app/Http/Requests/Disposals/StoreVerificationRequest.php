<?php

namespace App\Http\Requests\Disposals;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreVerificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('verification.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset_id' => ['nullable', 'exists:assets,id', 'required_unless:finding,unregistered'],
            'observed_asset_code' => ['nullable', 'string', 'max:255'],
            'finding' => ['required', Rule::in(['verified', 'missing', 'mismatch', 'unregistered'])],
            'notes' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'verified_at' => ['required', 'date'],
        ];
    }
}
