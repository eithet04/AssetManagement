<?php

namespace App\Http\Requests\Assets;

use App\Models\Asset;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAssetRequest extends FormRequest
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
            'asset_code' => ['nullable', 'string', 'max:255', 'unique:assets,asset_code'],
            'name' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_id' => ['nullable', Rule::exists('brands', 'id')->where('is_active', true)],
            'model' => ['nullable', 'string', 'max:255'],
            'category_id' => ['nullable', Rule::exists('items', 'id')->where('is_active', true)],
            'location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'serial_number' => ['nullable', 'string', 'max:255', 'unique:assets,serial_number'],
            'registration_quantity' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'registration_serial_numbers' => ['nullable', 'string', 'max:256000'],
            'unit_details' => ['nullable', 'array'],
            'unit_details.*.serial_number' => ['nullable', 'string', 'max:255'],
            'unit_details.*.location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'unit_details.*.condition' => ['nullable', Rule::in(Asset::CONDITIONS)],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'status' => ['required', Rule::in(['available'])],
            'purchase_record_id' => ['nullable', 'integer', 'exists:asset_purchase_records,id'],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
