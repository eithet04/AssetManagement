<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Support\MyanmarPhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class EmployeeController extends Controller
{
    public function index(Request $request): View
    {
        $userFilters = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'role_id' => ['nullable', 'integer', 'exists:roles,id'],
            'department_id' => ['nullable', 'integer', 'exists:departments,id'],
            'job_title_id' => ['nullable', 'integer', 'exists:job_titles,id'],
            'access' => ['nullable', Rule::in(['active', 'inactive'])],
        ]);

        $users = User::query()
            ->with(['role', 'employee.department', 'employee.jobTitle'])
            ->when($userFilters['q'] ?? null, function ($query, string $term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->where(fn ($matches) => $matches
                    ->whereRaw('LOWER(users.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$like])
                    ->orWhereHas('employee', fn ($employee) => $employee->whereRaw('LOWER(employee_code) LIKE ?', [$like])));
            })
            ->when($userFilters['role_id'] ?? null, fn ($query, int $id) => $query->where('role_id', $id))
            ->when($userFilters['department_id'] ?? null, fn ($query, int $id) => $query->whereHas('employee', fn ($employee) => $employee->where('department_id', $id)))
            ->when($userFilters['job_title_id'] ?? null, fn ($query, int $id) => $query->whereHas('employee', fn ($employee) => $employee->where('job_title_id', $id)))
            ->when($userFilters['access'] ?? null, fn ($query, string $access) => $query->where('is_active', $access === 'active'))
            ->orderBy('name')
            ->get();

        return view('admin.management', [
            'section' => 'users',
            'pageTitle' => 'Employees',
            'users' => $users,
            'userFilters' => $userFilters,
            'roles' => Role::query()->orderBy('name')->get(),
            'departments' => Department::query()->orderBy('name')->get(),
            'jobTitles' => JobTitle::query()->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $phone = trim((string) $request->input('phone', ''));
        $request->merge([
            'name' => trim((string) $request->input('name', '')),
            'email' => strtolower(trim((string) $request->input('email', ''))),
            'phone' => $phone === '' ? null : (MyanmarPhoneNumber::normalize($phone) ?? $phone),
        ]);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'ends_with:@gmail.com', 'unique:users,email'],
            'phone' => ['nullable', 'regex:/^\+959[2-9]\d{6,8}$/', 'unique:users,phone'],
            'role_id' => ['required', 'exists:roles,id'],
            'department_id' => ['nullable', Rule::exists('departments', 'id')->where('is_active', true)],
            'job_title_id' => ['nullable', Rule::exists('job_titles', 'id')->where('is_active', true)],
            'location_id' => ['nullable', Rule::exists('locations', 'id')->where('is_active', true)],
            'password' => ['required', 'confirmed', Password::min(8)->mixedCase()->numbers()->symbols()],
        ]);

        DB::transaction(function () use ($validated): void {
            $user = User::query()->create([
                'name' => $validated['name'],
                'email' => $validated['email'],
                'phone' => $validated['phone'] ?? null,
                'password' => $validated['password'],
                'role_id' => $validated['role_id'],
                'is_active' => true,
            ]);

            $roleSlug = Role::query()->whereKey($validated['role_id'])->value('slug');
            $hasProfileData = filled($validated['department_id'] ?? null)
                || filled($validated['job_title_id'] ?? null)
                || filled($validated['location_id'] ?? null);

            if ($roleSlug !== User::ROLE_ADMIN || $hasProfileData) {
                $profile = Employee::createForUser($user);
                $jobTitleId = $validated['job_title_id'] ?? null;
                $profile->update([
                    'department_id' => $validated['department_id'] ?? null,
                    'job_title_id' => $jobTitleId,
                    'job_title' => $jobTitleId ? JobTitle::query()->whereKey($jobTitleId)->value('name') : null,
                    'location_id' => $validated['location_id'] ?? null,
                    'phone' => $validated['phone'] ?? null,
                ]);
            }
        });

        return to_route('admin.users')->with('status', 'Employee account created.');
    }

    public function update(Request $request, User $user): RedirectResponse
    {
        if ($request->exists('employee_code')) {
            $request->merge(['employee_code' => mb_strtoupper(trim((string) $request->input('employee_code')))]);
        }
        $phoneProvided = $request->exists('phone');
        $phone = trim((string) $request->input('phone', ''));
        $request->merge([
            'phone' => $phone === '' ? null : (MyanmarPhoneNumber::normalize($phone) ?? $phone),
        ]);
        if ($request->exists('email')) {
            $request->merge(['email' => strtolower(trim((string) $request->input('email')))]);
        }

        $validated = $request->validate([
            'email' => ['sometimes', 'required', 'email', 'max:255', 'ends_with:@gmail.com', Rule::unique('users', 'email')->ignore($user->id)],
            'employee_code' => ['sometimes', 'required', 'string', 'max:255', Rule::unique('employees', 'employee_code')->ignore($user->employee?->id)],
            'employment_status' => ['sometimes', 'required', Rule::in(['active', 'inactive'])],
            'role_id' => ['required', 'exists:roles,id'],
            'is_active' => ['required', 'boolean'],
            'department_id' => [
                'nullable',
                Rule::exists('departments', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->department_id ?? 0)),
            ],
            'job_title_id' => [
                'nullable',
                Rule::exists('job_titles', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->job_title_id ?? 0)),
            ],
            'location_id' => [
                'nullable',
                Rule::exists('locations', 'id')->where(fn ($query) => $query
                    ->where('is_active', true)
                    ->orWhere('id', $user->employee?->location_id ?? 0)),
            ],
            'phone' => ['nullable', 'regex:/^\+959[2-9]\d{6,8}$/', Rule::unique('users', 'phone')->ignore($user->id)],
        ]);

        $isActive = (bool) $validated['is_active'];
        $newRole = Role::query()->findOrFail($validated['role_id']);
        $newRoleSlug = $newRole->slug;
        $newRoleName = $newRole->name;

        if ($user->is($request->user()) && (! $isActive || $user->role_id != $validated['role_id'])) {
            return to_route('admin.users')->with('status', 'You cannot deactivate your own account or change your own role.');
        }

        DB::transaction(function () use ($validated, $user, $phoneProvided, $isActive, $newRoleSlug, $newRoleName): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $previousIsActive = $user->is_active;
            $previousRoleId = $user->role_id;
            $previousEmail = $user->email;
            $emailChanged = isset($validated['email']) && $validated['email'] !== $previousEmail;
            $wasActiveAdmin = $user->is_active && $user->role?->slug === User::ROLE_ADMIN;
            $willBeActiveAdmin = $isActive && $newRoleSlug === User::ROLE_ADMIN;

            if ($wasActiveAdmin && ! $willBeActiveAdmin) {
                $this->ensureAnotherActiveAdminRemains();
            }
            if ($previousIsActive && ! $isActive) {
                $this->ensureHoldsNoAssets($user);
            }
            $this->ensureNoActiveMaintenanceAssignments($user, $isActive, $newRoleSlug, $isActive ? 'role_id' : 'is_active');

            if (array_key_exists('department_id', $validated)) {
                $employee = Employee::query()->where('user_id', $user->id)->first();
                $departmentChanged = $employee && (int) ($validated['department_id'] ?? 0) !== (int) $employee->department_id;
                if ($departmentChanged && (
                    Asset::query()->where('current_employee_id', $employee->id)->exists()
                    || AssetAssignment::query()->where('employee_id', $employee->id)->whereNull('closed_at')->exists()
                )) {
                    throw ValidationException::withMessages([
                        'department_id' => "Return or transfer the employee's currently assigned assets before changing departments.",
                    ]);
                }
            }

            $userFields = [
                'role_id' => $validated['role_id'],
                'is_active' => $isActive,
            ];
            if ($phoneProvided) {
                $userFields['phone'] = $validated['phone'] ?? null;
            }
            if ($emailChanged) {
                $userFields['email'] = $validated['email'];
            }
            $user->update($userFields);

            if ($emailChanged) {
                DB::table(config('auth.passwords.users.table'))->where('email', $previousEmail)->delete();
                Employee::query()->where('user_id', $user->id)->update(['email' => $validated['email']]);
            }

            $profileFields = array_intersect_key($validated, array_flip(['employee_code', 'employment_status']));
            if (array_key_exists('department_id', $validated)) {
                $profileFields['department_id'] = $validated['department_id'];
            }
            if (array_key_exists('job_title_id', $validated)) {
                $profileFields['job_title_id'] = $validated['job_title_id'];
                $profileFields['job_title'] = $validated['job_title_id']
                    ? JobTitle::query()->whereKey($validated['job_title_id'])->value('name')
                    : null;
            }
            if (array_key_exists('location_id', $validated)) {
                $profileFields['location_id'] = $validated['location_id'];
            }
            if ($phoneProvided) {
                $profileFields['phone'] = $validated['phone'] ?? null;
            }

            $existingProfile = Employee::query()->where('user_id', $user->id)->first();
            $hasAssignedProfileData = filled($profileFields['department_id'] ?? null)
                || filled($profileFields['job_title_id'] ?? null)
                || filled($profileFields['location_id'] ?? null)
                || filled($profileFields['employee_code'] ?? null)
                || filled($profileFields['employment_status'] ?? null);

            if ($existingProfile || $newRoleSlug !== User::ROLE_ADMIN || $hasAssignedProfileData) {
                $profile = $existingProfile ?? Employee::createForUser($user);
                if ($profileFields !== []) {
                    $profile->update($profileFields);
                }
            }

            if ($emailChanged) {
                $user->notify(new AssetOperationNotification(
                    'account_access',
                    'Sign-in Gmail changed',
                    "An administrator changed your sign-in Gmail from {$previousEmail} to {$user->email}. Use the new address to sign in.",
                    route('account'),
                    ['previous_email' => $previousEmail, 'email' => $user->email],
                ));
            }
            if ($previousIsActive !== $isActive || (int) $previousRoleId !== (int) $validated['role_id']) {
                $message = $isActive
                    ? "Your account is active. Your assigned role permission is {$newRoleName}."
                    : 'Your account has been disabled by an administrator.';
                $user->unsetRelation('role');
                $user->notify(new AssetOperationNotification(
                    'account_access',
                    'Account access updated',
                    $message,
                    $isActive && $user->dashboardRoute() ? route($user->dashboardRoute()) : route('login'),
                    ['is_active' => $isActive, 'role' => $newRoleSlug],
                ));
            }
        });

        return to_route('admin.users')->with('status', 'Employee access updated.');
    }

    public function destroy(Request $request, User $user): RedirectResponse
    {
        abort_unless($user->isNot($request->user()), 422, 'You cannot deactivate your own account.');

        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->is_active && $user->role?->slug === User::ROLE_ADMIN) {
                $this->ensureAnotherActiveAdminRemains();
            }
            if ($user->is_active) {
                $this->ensureHoldsNoAssets($user);
                $this->ensureNoActiveMaintenanceAssignments($user, false, $user->role?->slug, 'is_active');
            }

            $user->update(['is_active' => false]);
        });

        return to_route('admin.users')->with('status', 'Employee account deactivated.');
    }

    private function ensureAnotherActiveAdminRemains(): void
    {
        $activeAdmins = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($query) => $query->where('slug', User::ROLE_ADMIN))
            ->count();

        abort_if($activeAdmins <= 1, 422, 'At least one active administrator account must remain.');
    }

    private function ensureHoldsNoAssets(User $user): void
    {
        $heldAssetCodes = Asset::query()
            ->whereHas('currentEmployee', fn ($query) => $query->where('user_id', $user->id))
            ->orderBy('asset_code')
            ->pluck('asset_code');

        if ($heldAssetCodes->isNotEmpty()) {
            throw ValidationException::withMessages([
                'is_active' => "{$user->name} still holds {$heldAssetCodes->count()} ".Str::plural('asset', $heldAssetCodes->count())
                    .' ('.$heldAssetCodes->take(5)->implode(', ').($heldAssetCodes->count() > 5 ? ', ...' : '')
                    .'). Record their return or transfer the assets first, then deactivate the account.',
            ]);
        }
    }

    private function ensureNoActiveMaintenanceAssignments(User $user, bool $willBeActive, ?string $newRoleSlug, string $field): void
    {
        $hasActiveMaintenance = MaintenanceRecord::query()
            ->where('assigned_to_user_id', $user->id)
            ->whereIn('status', MaintenanceRecord::AT_IT)
            ->exists();

        if ($hasActiveMaintenance && (! $willBeActive || $newRoleSlug !== User::ROLE_IT_TECHNICIAN)) {
            throw ValidationException::withMessages([
                $field => 'Reassign or complete the active maintenance tasks before deactivating this account or changing its role.',
            ]);
        }
    }
}
