<?php

namespace App\Http\Requests\MasterData;

use App\Models\Location;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveLocationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('admin.manage');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var Location|null $location */
        $location = $this->route('location');

        if (! $location) {
            return [
                'name' => ['required', 'string', 'max:255'],
                'department_id' => ['nullable', Rule::exists('departments', 'id')],
            ];
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $location->department_id ?? 0)),
            ],
            'is_active' => ['required', 'boolean'],
        ];
    }
}
