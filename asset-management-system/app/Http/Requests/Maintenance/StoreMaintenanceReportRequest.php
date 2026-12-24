<?php

namespace App\Http\Requests\Maintenance;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMaintenanceReportRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('maintenance.report');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'asset_id' => ['required', 'integer', 'exists:assets,id'],
            'description' => ['required', 'string', 'min:5', 'max:'.TextLimits::NOTE_MAX],
            'problem_type' => ['nullable', Rule::exists('maintenance_problem_types', 'code')->where('is_active', true)],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:10240'],
        ];
    }
}
