<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Category;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CategoryController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:items,name', $this->uniqueNameRule()],
            'requires_maintenance' => ['nullable', 'boolean'],
        ]);

        Category::query()->create([
            'name' => $validated['name'],
            'code' => $this->generateCode($validated['name']),
            'requires_maintenance' => array_key_exists('requires_maintenance', $validated)
                ? (bool) $validated['requires_maintenance']
                : true,
        ]);

        return to_route('operations.categories')->with('status', 'Item created.');
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('items', 'name')->ignore($category->id), $this->uniqueNameRule($category)],
            'is_active' => ['required', 'boolean'],
            'requires_maintenance' => ['nullable', 'boolean'],
        ]);

        $category->update([
            'name' => $validated['name'],
            'is_active' => (bool) $validated['is_active'],
            'requires_maintenance' => array_key_exists('requires_maintenance', $validated)
                ? (bool) $validated['requires_maintenance']
                : $category->requires_maintenance,
        ]);

        return to_route('operations.categories')->with('status', 'Item updated.');
    }

    public function destroy(Category $category): RedirectResponse
    {
        $category->update(['is_active' => false]);

        return to_route('operations.categories')
            ->with('status', 'Item deleted from active use. Existing asset records were retained.');
    }

    private function generateCode(string $name): string
    {
        $base = Str::upper(Str::slug($name, '-')) ?: 'ITEM';
        $code = $base;
        $suffix = 2;

        while (Category::query()->where('code', $code)->exists()) {
            $code = $base.'-'.$suffix++;
        }

        return $code;
    }

    private function uniqueNameRule(?Category $ignore = null): Closure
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
