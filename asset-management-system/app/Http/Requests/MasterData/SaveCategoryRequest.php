<?php

namespace App\Http\Requests\MasterData;

use App\Models\Category;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveCategoryRequest extends FormRequest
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
        /** @var Category|null $category */
        $category = $this->route('category');

        $rules = [
            'name' => [
                'required',
                'string',
                'max:255',
                $category ? Rule::unique('items', 'name')->ignore($category->id) : 'unique:items,name',
                $this->uniqueNameRule($category),
            ],
            'requires_maintenance' => ['nullable', 'boolean'],
        ];

        if ($category) {
            $rules['is_active'] = ['required', 'boolean'];
        }

        return $rules;
    }

    private function uniqueNameRule(?Category $ignore): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($ignore): void {
            $exists = Category::query()
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $value))])
                ->when($ignore, fn ($query) => $query->whereKeyNot($ignore->getKey()))
                ->exists();

            if ($exists) {
                $fail('An item with this name already exists.');
            }
        };
    }
}
