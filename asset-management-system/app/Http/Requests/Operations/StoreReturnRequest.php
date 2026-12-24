<?php

namespace App\Http\Requests\Operations;

use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreReturnRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('returns.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'returned_at' => ['required', 'date'],
            'returned_condition' => ['required', Rule::in(['good', 'fair', 'damaged'])],
            'return_location_id' => ['required', Rule::exists('locations', 'id')->where('is_active', true)],
            'next_status' => ['required', Rule::in(['available', 'send_to_it'])],
            'remarks' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];
    }
}
