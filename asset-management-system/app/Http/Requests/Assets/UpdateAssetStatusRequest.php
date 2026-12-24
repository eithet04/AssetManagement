<?php

namespace App\Http\Requests\Assets;

use App\Models\Asset;
use App\Models\User;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateAssetStatusRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasAnyPermission(['assets.status', 'assets.manage']);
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
