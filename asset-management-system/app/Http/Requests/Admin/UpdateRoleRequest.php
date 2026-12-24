<?php

namespace App\Http\Requests\Admin;

use App\Models\Role;
use App\Support\RbacCatalog;
use App\Support\TextLimits;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateRoleRequest extends FormRequest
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
        /** @var Role $role */
        $role = $this->route('role');
        $moduleNames = array_keys(RbacCatalog::moduleMeta());

        $rules = [
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
            'data_scope' => ['required', Rule::in(array_keys(Role::SCOPES))],
            'module_scopes' => ['nullable', 'array'],
            'module_scopes.*' => ['nullable', Rule::in(array_keys(Role::SCOPES))],
            'permissions' => ['nullable', 'array'],
            'permissions.*' => ['integer', 'exists:permissions,id'],
        ];

        // Reject unknown module keys in module_scopes.
        $rules['module_scopes'][] = function (string $attribute, mixed $value, Closure $fail) use ($moduleNames): void {
            if (! is_array($value)) {
                return;
            }
            foreach (array_keys($value) as $module) {
                if (! in_array((string) $module, $moduleNames, true)) {
                    $fail("Unknown module scope key: {$module}.");
                }
            }
        };

        if (! $role->is_system) {
            $rules['name'] = ['required', 'string', 'max:120', $this->uniqueNameRule($role)];
        }

        return $rules;
    }

    private function uniqueNameRule(Role $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $exists = Role::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                ->whereKeyNot($ignore->getKey())
                ->exists();

            if ($exists) {
                $fail('A role with this name already exists.');
            }
        };
    }
}
