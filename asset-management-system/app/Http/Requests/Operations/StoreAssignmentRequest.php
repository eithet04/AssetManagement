<?php

namespace App\Http\Requests\Operations;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAssignmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('assignments.manage');
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'assignment_type' => strtolower((string) $this->input('assignment_type', 'employee')),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset_id' => ['required_without:asset_ids', 'prohibits:asset_ids', 'exists:assets,id'],
            'asset_ids' => ['required_without:asset_id', 'array', 'min:1', 'max:100'],
            'asset_ids.*' => ['required', 'integer', 'distinct', 'exists:assets,id'],
            'assignment_type' => ['required', Rule::in(['employee', 'location'])],
            'employee_id' => ['required_if:assignment_type,employee', 'prohibited_unless:assignment_type,employee', 'nullable', Rule::exists('employees', 'id')->where('employment_status', 'active')],
            'location_id' => ['required_if:assignment_type,location', 'prohibited_unless:assignment_type,location', 'nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'assigned_at' => ['required', 'date'],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
