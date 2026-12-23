<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Department;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class DepartmentController extends Controller
{
    public function index(): View
    {
        return view('admin.management', [
            'section' => 'departments',
            'pageTitle' => 'Departments',
            'departments' => Department::query()->withCount('employees')->withAssignmentCount()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', 'unique:departments,name'],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
        ]);

        Department::query()->create([
            ...$validated,
            'code' => $this->generateCode($validated['name']),
        ]);

        return to_route('admin.departments')->with('status', 'Department created.');
    }

    public function update(Request $request, Department $department): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique('departments', 'name')->ignore($department->id)],
            'description' => ['nullable', 'string', 'max:'.\App\Support\TextLimits::NOTE_MAX],
            'is_active' => ['required', 'boolean'],
        ]);

        DB::transaction(function () use ($department, $validated): void {
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            if ($department->is_active && ! (bool) $validated['is_active'] && $this->hasActiveReferences($department)) {
                throw ValidationException::withMessages([
                    'is_active' => 'Reassign active employees and locations before deactivating this department.',
                ]);
            }

            $department->update($validated);
        });

        return to_route('admin.departments')->with('status', 'Department updated.');
    }

    public function destroy(Department $department): RedirectResponse
    {
        DB::transaction(function () use ($department): void {
            $department = Department::query()->lockForUpdate()->findOrFail($department->id);
            if ($department->is_active && $this->hasActiveReferences($department)) {
                throw ValidationException::withMessages([
                    'is_active' => 'Reassign active employees and locations before deactivating this department.',
                ]);
            }

            $department->update(['is_active' => false]);
        });

        return to_route('admin.departments')
            ->with('status', 'Department deactivated. Existing employee and assignment records were retained.');
    }

    private function hasActiveReferences(Department $department): bool
    {
        return $department->employees()->where('employment_status', 'active')->exists()
            || $department->locations()->where('is_active', true)->exists();
    }

    private function generateCode(string $name): string
    {
        $base = Str::upper(Str::slug($name, '-')) ?: 'DEPT';
        $code = $base;
        $suffix = 2;

        while (Department::query()->where('code', $code)->exists()) {
            $code = $base.'-'.$suffix++;
        }

        return $code;
    }
}
