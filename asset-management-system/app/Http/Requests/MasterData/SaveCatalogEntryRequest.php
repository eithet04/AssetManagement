<?php

namespace App\Http\Requests\MasterData;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Shared validation request for standard catalog master data entries
 * (Brands, Suppliers, Disposal Methods, Disposal Reasons, Problem Types).
 */
class SaveCatalogEntryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('assets.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
