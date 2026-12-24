<?php

namespace App\Http\Requests\Admin;

use App\Models\Role;
use App\Support\TextLimits;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreRoleRequest extends FormRequest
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
        return [
            'name' => ['required', 'string', 'max:120', $this->uniqueNameRule()],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'data_scope' => ['required', Rule::in(array_keys(Role::SCOPES))],
            'copy_from_role_id' => ['nullable', 'integer', 'exists:roles,id'],
        ];
    }

    private function uniqueNameRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $exists = Role::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                ->exists();

            if ($exists) {
                $fail('A role with this name already exists.');
            }
        };
    }
}
