<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AuditLogController extends Controller
{
    private const ROLE_MODULES = [
        User::ROLE_ASSET_CONTROLLER => ['assets', 'assignments', 'requests', 'maintenance', 'purchasing', 'disposals', 'verification', 'reports'],
        User::ROLE_MANAGER => ['assets', 'assignments', 'requests', 'maintenance', 'reports'],
        User::ROLE_IT_TECHNICIAN => ['assets', 'maintenance', 'verification'],
        User::ROLE_HR_ADMIN_STAFF => ['people', 'administration'],
        User::ROLE_FINANCE_OFFICER => ['purchasing', 'reports'],
    ];

    public function index(Request $request): View
    {
        $filters = $request->validate([
            'user_id' => ['nullable', 'integer', 'min:1'],
            'role' => ['nullable', 'string', 'max:100'],
            'module' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'max:100'],
            'result' => ['nullable', 'in:success,failed'],
            'period' => ['nullable', 'in:today,week,month,year,custom'],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date_from'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $visible = $this->visibleLogs($request->user());
        $today = CarbonImmutable::today();
        $period = $filters['period'] ?? '';
        if ($period === 'today') {
            $visible->whereBetween('created_at', [$today->startOfDay(), $today->endOfDay()]);
        } elseif ($period === 'week') {
            $visible->whereBetween('created_at', [$today->startOfWeek(), $today->endOfWeek()]);
        } elseif ($period === 'month') {
            $visible->whereBetween('created_at', [$today->startOfMonth(), $today->endOfMonth()->endOfDay()]);
        } elseif ($period === 'year') {
            $visible->whereBetween('created_at', [$today->startOfYear(), $today->endOfYear()->endOfDay()]);
        } elseif ($period === 'custom') {
            if (! empty($filters['date_from'])) {
                $visible->where('created_at', '>=', CarbonImmutable::parse($filters['date_from'])->startOfDay());
            }
            if (! empty($filters['date_to'])) {
                $visible->where('created_at', '<=', CarbonImmutable::parse($filters['date_to'])->endOfDay());
            }
        }

        $visible
            ->when($filters['user_id'] ?? null, fn (Builder $query, int $userId) => $query->where('actor_user_id', $userId))
            ->when($filters['role'] ?? null, fn (Builder $query, string $role) => $query->where('actor_role', $role))
            ->when($filters['module'] ?? null, fn (Builder $query, string $module) => $query->where('module', $module))
            ->when($filters['action'] ?? null, fn (Builder $query, string $action) => $query->where('action', $action))
            ->when($filters['result'] ?? null, fn (Builder $query, string $result) => $query->where('result', $result))
            ->when($filters['q'] ?? null, function (Builder $query, string $search): void {
                $needle = '%'.addcslashes(trim($search), '%_\\').'%';
                $query->where(fn (Builder $searchQuery) => $searchQuery
                    ->where('actor_name', 'like', $needle)
                    ->orWhere('actor_email', 'like', $needle)
                    ->orWhere('subject_label', 'like', $needle)
                    ->orWhere('description', 'like', $needle)
                    ->orWhere('action', 'like', $needle));
            });

        $summaryQuery = $this->visibleLogs($request->user());
        $totalActivities = (clone $summaryQuery)->count();
        $successfulActivities = (clone $summaryQuery)->where('result', 'success')->count();
        $failedActivities = (clone $summaryQuery)->where('result', 'failed')->count();
        $loginActivities = (clone $summaryQuery)->where('module', 'authentication')->count();
        $changesToday = (clone $summaryQuery)->whereIn('action', ['updated', 'status_changed', 'role_changed', 'password_changed'])
            ->whereDate('created_at', $today->toDateString())->count();

        $users = (clone $summaryQuery)->select(['actor_user_id', 'actor_name'])->whereNotNull('actor_user_id')
            ->distinct()->orderBy('actor_name')->limit(150)->get();
        $roles = (clone $summaryQuery)->whereNotNull('actor_role')->distinct()->orderBy('actor_role')->pluck('actor_role');
        $modules = (clone $summaryQuery)->distinct()->orderBy('module')->pluck('module');
        $actions = (clone $summaryQuery)->distinct()->orderBy('action')->pluck('action');

        return view('admin.audit-logs', [
            'logs' => $visible->with('actor')->latest('created_at')->paginate(20)->withQueryString(),
            'filters' => $filters,
            'users' => $users,
            'roles' => $roles,
            'modules' => $modules,
            'actions' => $actions,
            'totalActivities' => $totalActivities,
            'successfulActivities' => $successfulActivities,
            'failedActivities' => $failedActivities,
            'loginActivities' => $loginActivities,
            'changesToday' => $changesToday,
        ]);
    }

    private function visibleLogs(User $user): Builder
    {
        $role = $user->role?->slug;
        $query = AuditLog::query();
        if ($user->isAdmin()) {
            return $query;
        }
        if ($user->dataScope() === Role::SCOPE_OWN) {
            return $query->where('actor_user_id', $user->id);
        }
        if ($user->isDepartmentScoped()) {
            $departmentId = (int) $user->employee?->department_id;
            $modules = self::ROLE_MODULES[$role] ?? ['assets', 'assignments', 'returns', 'transfers', 'requests', 'maintenance'];

            return $query->where(function (Builder $scope) use ($user, $departmentId, $modules): void {
                $scope->where('actor_user_id', $user->id);
                if ($departmentId > 0) {
                    $scope->orWhere(fn (Builder $departmentLogs) => $departmentLogs
                        ->where('department_id', $departmentId)
                        ->whereIn('module', $modules));
                }
            });
        }
        $modules = self::ROLE_MODULES[$role] ?? null;
        if ($role === User::ROLE_IT_TECHNICIAN) {
            $maintainableAssetIds = Asset::query()->maintainable()->selectRaw('CAST(id AS TEXT)');
            // audit_logs.subject_id is text (morph columns are polymorphic), while assets.id
            // is bigint on PostgreSQL. Cast the subquery to text to keep PostgreSQL comparisons valid.

            return $query->where(function (Builder $scope) use ($maintainableAssetIds): void {
                $scope->whereIn('module', ['maintenance', 'verification'])
                    ->orWhere(fn (Builder $assetLogs) => $assetLogs
                        ->where('module', 'assets')
                        ->where('subject_type', (new Asset)->getMorphClass())
                        ->whereIn('subject_id', $maintainableAssetIds));
            });
        }

        // Custom roles with `audit.view` and All-company scope can inspect system activity logs.
        if ($modules === null) {
            return $user->hasPermission('audit.view') ? $query : $query->whereRaw('1 = 0');
        }

        return $modules === [] ? $query->whereRaw('1 = 0') : $query->whereIn('module', $modules);
    }
}
