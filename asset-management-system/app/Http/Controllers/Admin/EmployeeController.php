<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\StoreEmployeeRequest;
use App\Http\Requests\Admin\UpdateEmployeeRequest;
use App\Models\Department;
use App\Models\JobTitle;
use App\Models\Role;
use App\Models\User;
use App\Services\Admin\EmployeeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    public function __construct(private readonly EmployeeService $employees) {}

    public function index(Request $request): View
    {
        $userFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
            'access' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        return view('admin.management', [
            'section' => 'users',
            'pageTitle' => 'Employees',
            'users' => $this->employees->list($userFilters),
            'userFilters' => $userFilters,
            'roles' => Role::query()->orderBy('name')->get(),
            'departments' => Department::query()->orderBy('name')->get(),
            'jobTitles' => JobTitle::query()->orderBy('name')->get(),
        ]);
    }

    public function store(StoreEmployeeRequest $request): RedirectResponse
    {
        $this->employees->create($request->validated());

        return to_route('admin.users')->with('status', 'Employee account created.');
    }

    public function update(UpdateEmployeeRequest $request, User $user): RedirectResponse
    {
        $status = $this->employees->update(
            $user,
            $request->user(),
            $request->validated(),
            $request->exists('phone'),
        );

        return to_route('admin.users')->with('status', $status);
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        $this->employees->deactivate($user, $request->user());

        return to_route('admin.users')->with('status', 'Employee account deactivated.');
    }
}
