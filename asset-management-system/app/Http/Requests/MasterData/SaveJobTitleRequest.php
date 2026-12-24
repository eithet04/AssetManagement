<?php

namespace App\Http\Requests\MasterData;

use App\Models\JobTitle;
use App\Support\TextLimits;
use Illuminate\Foundation\Http\FormRequest;

class SaveJobTitleRequest extends FormRequest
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
        /** @var JobTitle|null $jobTitle */
        $jobTitle = $this->route('jobTitle');

        $rules = [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:'.TextLimits::NOTE_MAX],
        ];

        if ($jobTitle) {
            $rules['is_active'] = ['required', 'boolean'];
        }

        return $rules;
    }
}
