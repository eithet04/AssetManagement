<?php

namespace App\Http\Requests\Maintenance;

use App\Models\MaintenanceRecord;
use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateMaintenanceProgressRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var MaintenanceRecord|null $record */
        $record = $this->route('maintenanceRecord');

        return $this->user()?->role?->slug === User::ROLE_IT_TECHNICIAN
            && $record !== null
            && $record->assigned_to_user_id === $this->user()->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::in(['in_progress', 'awaiting_receipt'])],
            'cost' => ['nullable', 'numeric', 'min:0'],
            'outcome' => ['required_if:status,awaiting_receipt', Rule::in(array_keys(MaintenanceRecord::OUTCOMES))],
            'condition' => ['required_if:status,awaiting_receipt', Rule::in(['good', 'fair', 'damaged'])],
            'repair_description' => ['required_if:status,awaiting_receipt', 'nullable', 'string', 'min:3', 'max:'.TextLimits::NOTE_MAX],
            'technical_notes' => ['required', 'string', 'min:3', 'max:'.TextLimits::NOTE_MAX],
            'replaced_parts' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'outcome.required_if' => 'Choose whether the asset was repaired or cannot be repaired.',
        ];
    }
}
