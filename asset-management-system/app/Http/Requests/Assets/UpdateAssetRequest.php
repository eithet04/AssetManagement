<?php

namespace App\Http\Requests\Assets;

use App\Models\Asset;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssetRequest extends FormRequest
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
        /** @var Asset $asset */
        $asset = $this->route('asset');

        return [
            'status' => ['sometimes', Rule::in([$asset->status])],
            'asset_code' => ['required', 'string', 'max:255', Rule::unique('assets', 'asset_code')->ignore($asset->id)],
            'name' => ['required', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:255'],
            'brand_id' => [
                'nullable',
                Rule::exists('brands', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->brand_id ?? 0)),
            ],
            'model' => ['nullable', 'string', 'max:255'],
            'category_id' => [
                'required',
                Rule::exists('items', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->category_id)),
            ],
            'location_id' => [
                'nullable',
                Rule::exists('locations', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $asset->location_id ?? 0)),
            ],
            'serial_number' => ['nullable', 'string', 'max:255', Rule::unique('assets', 'serial_number')->ignore($asset->id)],
            'purchase_date' => ['nullable', 'date', 'before_or_equal:today'],
            'purchase_cost' => ['nullable', 'numeric', 'gt:0', 'max:9999999999.99'],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'remarks' => [
                Rule::requiredIf($this->input('condition') !== $asset->condition),
                'nullable',
                'string',
                'min:3',
                'max:'.TextLimits::NOTE_MAX,
            ],
        ];
    }
}
