<?php

namespace App\Http\Requests\Maintenance;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class CompleteMaintenanceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('maintenance.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'final_condition' => ['required', Rule::in(['good', 'fair', 'damaged'])],
            'asset_status' => ['required', Rule::in(['available', 'assigned'])],
            'cost' => ['nullable', 'numeric', 'min:0', 'max:9999999999.99'],
            'repair_description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'handover_remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
