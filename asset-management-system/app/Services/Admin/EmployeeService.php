<?php

namespace App\Services\Admin;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Support\RecordDeletionGuard;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Business logic for managing employee user accounts, profiles, access guards, and notifications.
 */
class EmployeeService
{
    /**
     * @param  array<string, mixed>  $filters
     * @return Collection<int, User>
     */
    public function list(array $filters): Collection
    {
        return User::query()
            ->with(['role', 'employee.department', 'employee.jobTitle'])
            ->when($filters['q'] ?? null, function ($query, string $term): void {
                $like = '%'.mb_strtolower($term).'%';
                $query->where(fn ($matches) => $matches
                    ->whereRaw('LOWER(users.name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(users.email) LIKE ?', [$like])
                    ->orWhereHas('employee', fn ($employee) => $employee->whereRaw('LOWER(employee_code) LIKE ?', [$like])));
            })
            ->when($filters['role_id'] ?? null, fn ($query, int $id) => $query->where('role_id', $id))
            ->when($filters['department_id'] ?? null, fn ($query, int $id) => $query->whereHas('employee', fn ($employee) => $employee->where('department_id', $id)))
            ->when($filters['job_title_id'] ?? null, fn ($query, int $id) => $query->whereHas('employee', fn ($employee) => $employee->where('job_title_id', $id)))
            ->when($filters['access'] ?? null, fn ($query, string $access) => $query->where('is_active', $access === 'active'))
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function create(array $validated): User
    {
        return DB::transaction(function () use ($validated): User {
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

            return $user;
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return string Status message for flash feedback
     */
    public function update(User $user, User $actor, array $validated, bool $phoneProvided): string
    {
        $isActive = (bool) $validated['is_active'];
        $newRole = Role::query()->findOrFail($validated['role_id']);
        $newRoleSlug = $newRole->slug;
        $newRoleName = $newRole->name;

        if ($user->is($actor) && (! $isActive || $user->role_id != $validated['role_id'])) {
            return 'You cannot deactivate your own account or change your own role.';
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
                $this->ensureCanDeactivate($user);
            } else {
                $this->ensureNoActiveMaintenanceAssignments($user, $isActive, $newRoleSlug, $isActive ? 'role_id' : 'is_active');
            }

            $this->ensureDepartmentChangeAllowed($user, $validated);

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

            $this->syncEmployeeProfile($user, $validated, $phoneProvided, $newRoleSlug);
            $this->sendAccountNotifications($user, $emailChanged, $previousEmail, $previousIsActive, $isActive, $previousRoleId, (int) $validated['role_id'], $newRoleSlug, $newRoleName);
        });

        return 'Employee access updated.';
    }

    public function deactivate(User $user, User $actor): void
    {
        abort_unless($user->isNot($actor), 422, 'You cannot deactivate your own account.');

        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            if ($user->is_active && $user->role?->slug === User::ROLE_ADMIN) {
                $this->ensureAnotherActiveAdminRemains();
            }
            if ($user->is_active) {
                $this->ensureCanDeactivate($user);
            }

            $user->update(['is_active' => false]);
        });
    }

    private function ensureCanDeactivate(User $user): void
    {
        $this->ensureHoldsNoAssets($user);
        $this->ensureNoActiveMaintenanceAssignments($user, false, $user->role?->slug, 'is_active');

        if ($reason = RecordDeletionGuard::userBlockingReason($user)) {
            throw ValidationException::withMessages(['is_active' => $reason]);
        }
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

    /**
     * @param  array<string, mixed>  $validated
     */
    private function ensureDepartmentChangeAllowed(User $user, array $validated): void
    {
        if (! array_key_exists('department_id', $validated)) {
            return;
        }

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

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncEmployeeProfile(User $user, array $validated, bool $phoneProvided, string $newRoleSlug): void
    {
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
    }

    private function sendAccountNotifications(
        User $user,
        bool $emailChanged,
        string $previousEmail,
        bool $previousIsActive,
        bool $isActive,
        int $previousRoleId,
        int $newRoleId,
        string $newRoleSlug,
        string $newRoleName,
    ): void {
        if ($emailChanged) {
            $user->notify(new AssetOperationNotification(
                'account_access',
                'Sign-in Gmail changed',
                "An administrator changed your sign-in Gmail from {$previousEmail} to {$user->email}. Use the new address to sign in.",
                route('account'),
                ['previous_email' => $previousEmail, 'email' => $user->email],
            ));
        }

        if ($previousIsActive !== $isActive || $previousRoleId !== $newRoleId) {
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
    }
}
