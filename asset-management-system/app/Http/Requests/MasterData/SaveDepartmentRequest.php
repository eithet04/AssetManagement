<?php

namespace App\Http\Requests\MasterData;

use App\Models\Department;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveDepartmentRequest extends FormRequest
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
        /** @var Department|null $department */
        $department = $this->route('department');

        $rules = [
            'name' => [
                'required',
                'string',
                'max:255',
                $department ? Rule::unique('departments', 'name')->ignore($department->id) : 'unique:departments,name',
            ],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];

        if ($department) {
            $rules['is_active'] = ['required', 'boolean'];
        }

        return $rules;
    }
}
