<?php

namespace App\Http\Requests\Assets;

use App\Models\Asset;
use App\Models\Role;
use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssetStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();
        if (! $user || ! $user->hasAnyPermission(['assets.status', 'assets.manage'])) {
            return false;
        }

        $asset = $this->route('asset');
        if ($asset instanceof Asset) {
            if ($user->isDepartmentScoped()) {
                $departmentId = $user->employee?->department_id;
                if (! $departmentId) {
                    return false;
                }

                return Asset::query()->forDepartment((int) $departmentId)->whereKey($asset->id)->exists();
            }

            if ($user->dataScope() === Role::SCOPE_OWN) {
                return $asset->currentEmployee?->user_id === $user->id;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['sometimes', Rule::in(Asset::STATUSES)],
            'condition' => ['required', Rule::in(Asset::CONDITIONS)],
            'remarks' => [
                $this->user()?->role?->slug === User::ROLE_ASSET_CONTROLLER ? 'required' : 'nullable',
                'string',
                'min:3',
                'max:'.TextLimits::NOTE_MAX,
            ],
        ];
    }
}
