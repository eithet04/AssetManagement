<?php

namespace App\Http\Requests\Consumables;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveConsumableItemRequest extends FormRequest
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
            'item_id' => ['nullable', 'integer', Rule::exists('items', 'id')->where('is_active', true)],
            'name' => [Rule::requiredIf(! $this->filled('item_id')), 'string', 'max:255'],
            'category_id' => [Rule::requiredIf(! $this->filled('item_id')), 'nullable', 'integer', 'exists:items,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'unit_of_measure' => ['required', 'string', 'max:40'],
            'minimum_stock' => ['required', 'integer', 'min:0', 'max:100000000'],
            'unit_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'storage_location_id' => ['nullable', 'integer', 'exists:locations,id'],
        ];
    }
}
