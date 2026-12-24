<?php

namespace App\Http\Requests\Operations;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreTransferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('transfers.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset_id' => ['required', 'exists:assets,id'],
            'to_employee_id' => ['prohibits:to_location_id', 'nullable', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'to_location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'transferred_at' => ['required', 'date'],
            'reason' => ['required', 'string', 'max:5000'],
        ];
    }
}
