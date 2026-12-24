<?php

namespace App\Http\Requests\Purchases;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('purchases.manage');
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('save_action') !== 'draft' && ! $this->has('items') && $this->filled('item_name')) {
            $this->merge(['items' => [[
                'item_name' => $this->input('item_name'),
                'inventory_type' => $this->input('inventory_type', 'asset'),
                'category_id' => $this->input('category_id'),
                'brand' => $this->input('brand'),
                'brand_id' => $this->input('brand_id'),
                'model' => $this->input('model'),
                'quantity' => $this->input('quantity'),
                'purchase_cost' => $this->input('purchase_cost'),
                'description' => $this->input('description'),
            ]]]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->input('save_action') === 'draft') {
            return [
                'draft_id' => ['nullable', 'integer', 'exists:purchase_masters,id'],
                'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
                'received_at' => ['nullable', 'date', 'before_or_equal:today'],
                'purchase_order_reference' => ['nullable', 'string', 'max:255'],
                'payment_method' => ['nullable', Rule::in(['cash', 'bank_transfer', 'card', 'cheque', 'other'])],
                'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
                'notes' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
                'items' => ['nullable', 'array', 'max:100'],
                'invoice' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
            ];
        }

        $masterOnly = $this->boolean('master_only');

        return [
            'draft_id' => ['nullable', 'integer', 'exists:purchase_masters,id'],
            'save_action' => ['nullable', Rule::in(['draft', 'submit'])],
            'supplier_id' => [$masterOnly ? 'required' : 'nullable', 'integer', Rule::exists('suppliers', 'id')->where('is_active', true)],
            'supplier' => [$masterOnly ? 'prohibited' : 'nullable', 'required_without:supplier_id', 'string', 'max:255'],
            'purchase_order_reference' => ['nullable', 'string', 'max:255'],
            'payment_method' => ['nullable', Rule::in(['cash', 'bank_transfer', 'card', 'cheque', 'other'])],
            'discount' => ['nullable', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99'],
            'notes' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'received_at' => ['required', 'date', 'before_or_equal:today'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'items.*.inventory_type' => ['sometimes', Rule::in(['asset', 'consumable'])],
            'items.*.item_name' => [$masterOnly ? 'prohibited' : 'required_unless:items.*.inventory_type,consumable', 'nullable', 'string', 'max:255'],
            'items.*.brand' => ['nullable', 'string', 'max:255'],
            'items.*.brand_id' => ['nullable', Rule::exists('brands', 'id')->where('is_active', true)],
            'items.*.model' => ['nullable', 'string', 'max:255'],
            'items.*.quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'items.*.purchase_cost' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'items.*.description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'invoice' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:10240'],
        ];
    }
}
