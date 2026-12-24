<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\SaveCategoryRequest;
use App\Models\Category;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;

class CategoryController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function store(SaveCategoryRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        Category::query()->create([
            'name' => $validated['name'],
            'code' => $this->masterData->uniqueCode(Category::class, $validated['name'], 'ITEM', '-', true),
            'requires_maintenance' => array_key_exists('requires_maintenance', $validated)
                ? (bool) $validated['requires_maintenance']
                : true,
        ]);

        return to_route('operations.categories')->with('status', 'Item created.');
    }

    public function update(SaveCategoryRequest $request, Category $category): RedirectResponse
    {
        $validated = $request->validated();

        if ($category->is_active && ! (bool) $validated['is_active']) {
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::categoryBlockingReason($category));
        }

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
        $this->masterData->assertCanDeactivate(RecordDeletionGuard::categoryBlockingReason($category));
        $category->update(['is_active' => false]);

        return to_route('operations.categories')->with('status', 'Item deleted from active use.');
    }
}
