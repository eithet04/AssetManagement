<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\AssetPurchaseRecord;
use App\Models\AssetRequest;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\MaintenanceRecord;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

class AuditLogger
{
    /**
     * @param  array<string, mixed>  $changes
     * @param  array<string, mixed>  $details
     * @param  array{name?: string, email?: string|null, role?: string|null}  $actorSnapshot
     */
    public function record(
        ?User $actor,
        string $module,
        string $action,
        string $description,
        string $result = 'success',
        ?Model $subject = null,
        array $changes = [],
        array $details = [],
        ?int $departmentId = null,
        ?Request $request = null,
        array $actorSnapshot = [],
    ): void {
        try {
            $actorRole = $actor?->role?->name;
            $actorName = $actor?->name ?? ($actorSnapshot['name'] ?? 'System');
            $actorEmail = $actor?->email ?? ($actorSnapshot['email'] ?? null);
            $actorRole ??= $actorSnapshot['role'] ?? null;

            AuditLog::query()->create([
                'actor_user_id' => $actor?->getKey(),
                'actor_name' => Str::limit($actorName, 255, ''),
                'actor_email' => $actorEmail ? Str::limit($actorEmail, 255, '') : null,
                'actor_role' => $actorRole ? Str::limit($actorRole, 255, '') : null,
                'module' => Str::limit($module, 100, ''),
                'action' => Str::limit($action, 100, ''),
                'result' => $result === 'failed' ? 'failed' : 'success',
                'subject_type' => $subject?->getMorphClass(),
                'subject_id' => $subject ? (string) $subject->getKey() : null,
                'subject_label' => $subject ? Str::limit($this->subjectLabel($subject), 255, '') : null,
                'department_id' => $departmentId ?? ($subject ? $this->departmentId($subject) : null),
                'description' => $description,
                'changes' => $this->scrub($changes),
                'details' => $this->scrub($details),
                'ip_address' => $request?->ip(),
                'user_agent' => $request ? Str::limit((string) $request->userAgent(), 2000, '') : null,
                'route_name' => $request?->route()?->getName(),
                'created_at' => now(),
            ]);
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    public function recordFailedLogin(string $identifier, ?Request $request = null): void
    {
        $account = filter_var($identifier, FILTER_VALIDATE_EMAIL)
            ? User::query()->where('email', $identifier)->first()
            : User::query()->whereHas('employee', fn ($query) => $query->where('employee_code', mb_strtoupper($identifier)))->first();
        $label = $account?->name ?? Str::limit(trim($identifier) ?: 'Unknown account', 255, '');

        $this->record(
            actor: $account,
            module: 'authentication',
            action: 'login_failed',
            description: "{$label} failed to sign in.",
            result: 'failed',
            request: $request,
            actorSnapshot: ['name' => $label, 'email' => filter_var($identifier, FILTER_VALIDATE_EMAIL) ? $identifier : null],
        );
    }

    public function recordAuthentication(User $user, string $action, ?Request $request = null): void
    {
        $description = match ($action) {
            'login' => "{$user->name} signed in.",
            'logout' => "{$user->name} signed out.",
            default => "{$user->name} completed an authentication event.",
        };

        $this->record($user, 'authentication', $action, $description, request: $request);
    }

    public function moduleForModel(Model $model): string
    {
        return match (true) {
            $model instanceof Asset => 'assets',
            $model instanceof AssetAssignment => 'assignments',
            $model instanceof AssetRequest => 'requests',
            $model instanceof MaintenanceRecord => 'maintenance',
            $model instanceof AssetPurchaseRecord => 'purchasing',
            $model instanceof AssetDisposal => 'disposals',
            $model instanceof User, $model instanceof Employee, $model instanceof Department => 'people',
            default => match (Str::lower(class_basename($model))) {
                'assetreturn', 'assettransfer', 'assetactivity', 'assetstatushistory' => 'assets',
                'maintenancehistory' => 'maintenance',
                'assetverificationitem', 'assetverificationsession' => 'verification',
                'category', 'location', 'companysetting', 'role' => 'administration',
                default => 'system',
            },
        };
    }

    public function moduleForRoute(string $routeName): ?string
    {
        return match (true) {
            Str::startsWith($routeName, ['admin.users']) => 'people',
            Str::startsWith($routeName, ['admin.locations', 'admin.categories', 'admin.settings']) => 'administration',
            Str::contains($routeName, ['purchases', 'purchase']) => 'purchasing',
            Str::contains($routeName, ['maintenance', 'inspections', 'it.reports']) => 'maintenance',
            Str::contains($routeName, ['disposals']) => 'disposals',
            Str::contains($routeName, ['requests']) => 'requests',
            Str::contains($routeName, ['assignments', 'returns', 'transfers', 'assets', 'categories', 'status', 'history']) => 'assets',
            Str::contains($routeName, ['reports', 'analytics', 'export']) => 'reports',
            Str::contains($routeName, ['profile', 'password', 'account']) => 'account',
            Str::startsWith($routeName, ['admin.']) => 'administration',
            default => null,
        };
    }

    public function subjectLabel(Model $subject): string
    {
        return match (true) {
            $subject instanceof Asset => trim($subject->asset_code.' '.$subject->name),
            $subject instanceof AssetPurchaseRecord => 'Purchase #'.$subject->getKey().' · '.$subject->itemLabel(),
            $subject instanceof AssetRequest => 'Asset request AR-'.str_pad((string) $subject->getKey(), 3, '0', STR_PAD_LEFT),
            $subject instanceof MaintenanceRecord => 'Maintenance for '.$subject->asset?->asset_code,
            $subject instanceof AssetAssignment => 'Assignment for '.$subject->asset?->asset_code,
            $subject instanceof AssetDisposal => 'Disposal for '.$subject->asset?->asset_code,
            $subject instanceof Employee => trim($subject->first_name.' '.$subject->last_name).' ('.$subject->employee_code.')',
            $subject instanceof Category => 'Item · '.$subject->name,
            $subject instanceof User, $subject instanceof Department => $subject->name,
            default => Str::headline(class_basename($subject)).' #'.$subject->getKey(),
        };
    }

    public function departmentId(Model $subject): ?int
    {
        $departmentId = match (true) {
            $subject instanceof AssetRequest => $subject->department_id,
            $subject instanceof AssetAssignment => $subject->department_id,
            $subject instanceof Employee => $subject->department_id,
            $subject instanceof User => $subject->employee?->department_id,
            $subject instanceof Asset => $subject->currentEmployee?->department_id,
            default => null,
        };

        return $departmentId ? (int) $departmentId : null;
    }

    /** @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function scrub(array $values): array
    {
        $sensitive = ['password', 'password_confirmation', 'current_password', 'remember_token', 'otp', 'token', 'secret', 'authorization', 'api_key'];
        $safe = [];
        foreach ($values as $key => $value) {
            $keyText = Str::lower((string) $key);
            if (collect($sensitive)->contains(fn (string $word): bool => Str::contains($keyText, $word))) {
                continue;
            }
            $safe[$key] = is_array($value) ? $this->scrub($value) : $value;
        }

        return $safe;
    }
}
