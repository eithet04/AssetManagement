<?php

namespace App\Http\Requests\Consumables;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreConsumableTransactionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('consumables.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['in', 'out', 'adjustment'])],
            'quantity' => ['required', 'integer', 'min:1', 'max:100000000'],
            'direction' => ['required_if:type,adjustment', 'nullable', Rule::in(['increase', 'decrease'])],
            'purchase_record_id' => ['nullable', 'integer', 'exists:asset_purchase_records,id'],
            'unit_cost' => [Rule::requiredIf($this->input('type') === 'in' && ! $this->filled('purchase_record_id')), 'nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'supplier' => [Rule::requiredIf($this->input('type') === 'in' && ! $this->filled('purchase_record_id')), 'nullable', 'string', 'max:255'],
            'reference' => ['nullable', 'string', 'max:255'],
            'storage_location_id' => ['nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'recipient_type' => ['required_if:type,out', 'nullable', Rule::in(['employee', 'location'])],
            'recipient_employee_id' => ['required_if:recipient_type,employee', 'nullable', 'integer', 'exists:employees,id'],
            'recipient_location_id' => ['required_if:recipient_type,location', 'nullable', 'integer', Rule::exists('locations', 'id')->where('is_active', true)],
            'recipient_manager_user_id' => ['required_if:recipient_type,location', 'nullable', 'integer', Rule::exists('users', 'id')->where('is_active', true)],
            'purpose' => ['required_if:type,out', 'nullable', 'string', 'max:255'],
            'reason' => ['required_if:type,adjustment', 'nullable', Rule::in(['damaged', 'lost', 'count_correction', 'expired', 'other'])],
            'notes' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
        ];
    }
}
