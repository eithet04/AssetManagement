<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MasterData\SaveDepartmentRequest;
use App\Models\Department;
use App\Services\Admin\MasterDataService;
use App\Support\RecordDeletionGuard;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DepartmentController extends Controller
{
    public function __construct(private readonly MasterDataService $masterData) {}

    public function index(): View
    {
        return view('admin.management', [
            'section' => 'departments',
            'pageTitle' => 'Departments',
            'departments' => Department::query()->withCount(['employees', 'locations'])->withAssignmentCount()->orderBy('name')->get(),
        ]);
    }

    public function store(SaveDepartmentRequest $request): RedirectResponse
    {
        $validated = $request->validated();

        Department::query()->create([
            ...$validated,
            'code' => $this->masterData->uniqueCode(Department::class, $validated['name'], 'DEPT', '-', true),
        ]);

        return to_route('admin.departments')->with('status', 'Department created.');
    }

    public function update(SaveDepartmentRequest $request, Department $department): RedirectResponse
    {
        $validated = $request->validated();

        DB::transaction(function () use ($department, $validated): void {
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            if ($department->is_active && ! (bool) $validated['is_active']) {
                $this->masterData->assertCanDeactivate(RecordDeletionGuard::departmentBlockingReason($department));
            }

            $department->update($validated);
        });

        return to_route('admin.departments')->with('status', 'Department updated.');
    }

    public function destroy(Department $department): RedirectResponse
    {
        DB::transaction(function () use ($department): void {
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            $this->masterData->assertCanDeactivate(RecordDeletionGuard::departmentBlockingReason($department));
            $department->update(['is_active' => false]);
        });

        return to_route('admin.departments')->with('status', 'Department deactivated.');
    }
}
