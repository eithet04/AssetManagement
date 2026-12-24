<?php

namespace App\Http\Requests\Operations;

use App\Models\AssetRequest;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOwnAssetRequestForm extends FormRequest
{
    public function authorize(): bool
    {
        /** @var AssetRequest|null $assetRequest */
        $assetRequest = $this->route('assetRequest');

        return $assetRequest !== null
            && $assetRequest->requester_user_id === $this->user()?->id
            && $assetRequest->status === 'pending'
            && in_array($this->user()?->role?->slug, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'category_id' => ['required', Rule::exists('items', 'id')->where('is_active', true)],
            'business_reason' => ['required', 'string', 'min:10', 'max:5000'],
        ];
    }
}
