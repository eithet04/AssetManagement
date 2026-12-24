<?php

namespace App\Http\Requests\Maintenance;

use App\Models\Asset;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreInspectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Asset|null $asset */
        $asset = $this->route('asset');

        return $asset !== null && (bool) $this->user()?->can('inspectCondition', $asset);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'technical_notes' => ['required', 'string', 'min:3', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
