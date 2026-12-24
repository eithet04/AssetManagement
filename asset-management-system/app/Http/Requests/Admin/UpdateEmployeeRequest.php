<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Support\MyanmarPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateEmployeeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasPermission('admin.manage');
    }

    protected function prepareForValidation(): void
    {
        if ($this->exists('employee_code')) {
            $this->merge(['employee_code' => mb_strtoupper(trim((string) $this->input('employee_code')))]);
        }

        $phone = trim((string) $this->input('phone', ''));
        $this->merge([
            'phone' => $phone === '' ? null : (MyanmarPhoneNumber::normalize($phone) ?? $phone),
        ]);

        if ($this->exists('email')) {
            $this->merge(['email' => strtolower(trim((string) $this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        /** @var User $user */
        $user = $this->route('user');

        return [
            'email' => ['sometimes', 'required', 'email', 'max:255', 'ends_with:@gmail.com', Rule::unique('users', 'email')->ignore($user->id)],
            'employee_code' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('employees', 'employee_code')->ignore($user->employee?->id)],
            'employment_status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'role_id' => ['required', 'exists:roles,id'],
            'is_active' => ['required', 'boolean'],
            'department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->department_id ?? 0)),
            ],
            'job_title_id' => [
                'nullable',
                Rule::exists('job_titles', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->job_title_id ?? 0)),
            ],
            'location_id' => [
                'nullable',
                Rule::exists('locations', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->location_id ?? 0)),
            ],
            'phone' => ['nullable', 'regex:/^\+959[2-9]\d{6,8}$/', Rule::unique('users', 'phone')->ignore($user->id)],
        ];
    }
}
