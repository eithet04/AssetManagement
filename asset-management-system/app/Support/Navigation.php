<?php

namespace App\Support;

use App\Models\AssetRequest;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * The sidebar menu for each role, in one place.
 *
 * A menu is a short list of entries. An entry is either a single link (Dashboard,
 * Notifications) or a collapsible group of related links (Assets, Daily operations...).
 * Only the group holding the current page starts open, so the menu stays compact.
 *
 * An item is highlighted when the current route matches its route (or one of its
 * extra `active` route names). Links to a section of a page (`fragment`) are never
 * highlighted by the server, so only one item is ever active.
 */
final class Navigation
{
    /**
     * The menu for a user, ready to render.
     *
     * @return list<array{type: 'link', label: string, icon: string, url: string, active: bool, badge: int|null}|array{type: 'group', key: string, label: string, icon: string, active: bool, badge: int|null, items: list<array{type: 'link', label: string, icon: string, url: string, active: bool, badge: int|null}>}>
     */
    public static function for(User $user): array
    {
        $menu = self::menuForUser($user);
        $badges = self::badgeCounts($user, $menu);

        return array_map(function (array $entry) use ($badges): array {
            if (! isset($entry['items'])) {
                return self::resolveLink($entry, $badges);
            }

            $items = array_map(fn (array $item): array => self::resolveLink($item, $badges), $entry['items']);
            $badge = array_sum(array_map(fn (array $item): int => (int) $item['badge'], $items));

            return [
                'type' => 'group',
                'key' => str($entry['label'])->slug()->toString(),
                'label' => $entry['label'],
                'icon' => $entry['icon'],
                'active' => in_array(true, array_column($items, 'active'), true),
                'badge' => $badge ?: null,
                'items' => $items,
            ];
        }, $menu);
    }

    /**
     * The name of the group holding the current page, for the breadcrumb.
     * Returns null when the current page is a top-level link or not in the menu.
     *
     * @param  list<array<string, mixed>>  $menu  the result of {@see self::for()}
     */
    public static function activeGroupLabel(array $menu): ?string
    {
        foreach ($menu as $entry) {
            if ($entry['type'] === 'group' && $entry['active']) {
                return $entry['label'];
            }
        }

        return null;
    }

    /**
     * Whether the current page is one of the menu's top-level links.
     *
     * @param  list<array<string, mixed>>  $menu  the result of {@see self::for()}
     */
    public static function activeIsTopLevel(array $menu): bool
    {
        foreach ($menu as $entry) {
            if ($entry['type'] === 'link' && $entry['active']) {
                return true;
            }
        }

        return false;
    }

    /**
     * Every link in a role's menu, groups flattened.
     *
     * @return list<array{label: string, icon: string, route: string, params?: array<string, mixed>, fragment?: string, active?: list<string>, badge?: string}>
     */
    public static function linksFor(?string $role): array
    {
        $links = [];

        foreach (self::menuFor($role) as $entry) {
            array_push($links, ...($entry['items'] ?? [$entry]));
        }

        return $links;
    }

    /**
     * The raw menu definition per role.
     *
     * @return list<array<string, mixed>>
     */
    public static function menuFor(?string $role): array
    {
        $dashboard = fn (string $route, array $extra = []): array => self::link('Dashboard', 'dashboard', $route, $extra);
        $notifications = self::link('Notifications', 'notifications', 'operations.notifications', ['badge' => 'notifications']);
        $reports = self::group('Reports', 'reports', [
            self::link('Reports', 'reports', 'operations.reports'),
            self::link('Asset history', 'history', 'operations.history'),
        ]);
        $adminReports = self::group('Reports', 'reports', [
            self::link('Analytics', 'reports', 'operations.analytics'),
            self::link('Reports', 'file-text', 'operations.reports'),
            self::link('Asset history', 'history', 'operations.history'),
        ]);
        // Phase 11: assignments, returns, transfers and requests are one page (tabs by role).
        $assetOperations = self::link('Asset operations', 'assignments', 'operations.assignments', ['badge' => 'pendingRequests']);
        $dailyOperations = self::group('Daily operations', 'assignments', [
            $assetOperations,
            self::link('Maintenance', 'maintenance', 'operations.maintenance'),
        ]);
        $managerOperations = self::group('Daily operations', 'assignments', [$assetOperations]);
        $purchasing = self::link('Purchases', 'purchases', 'operations.purchases', ['active' => ['operations.purchases.create']]);
        $disposalGroup = self::group('Disposal', 'disposals', [
            self::link('Disposals', 'disposals', 'operations.disposals'),
            self::link('Disposal methods', 'sliders', 'operations.disposal-methods'),
            self::link('Disposal reasons', 'file-text', 'operations.disposal-reasons'),
        ]);

        $menu = match ($role) {
            User::ROLE_ADMIN => [
                $dashboard('admin.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Asset register', 'assets', 'operations.assets'),
                    self::link('Stock by model', 'layers', 'operations.stock-by-model'),
                    self::link('Items', 'categories', 'operations.categories'),
                    self::link('Brands', 'tag', 'operations.brands'),
                    self::link('Suppliers', 'building', 'operations.suppliers'),
                    self::link('Problem types', 'alert', 'operations.problem-types'),
                    self::link('Consumable inventory', 'box', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports', 'operations.consumables.import.index']]),
                    self::link('Status & condition', 'status', 'operations.status'),
                    self::link('Employee assets', 'people', 'operations.people'),
                ]),
                $dailyOperations,
                $purchasing,
                $disposalGroup,
                $adminReports,
                self::group('Administration', 'settings', [
                    self::link('Locations', 'locations', 'admin.locations'),
                    self::link('Departments', 'departments', 'admin.departments'),
                    self::link('Job titles', 'briefcase', 'admin.job-titles'),
                    self::link('Employees', 'users', 'admin.users'),
                    self::link('Roles & permissions', 'shield', 'admin.roles', ['active' => ['admin.roles.edit']]),
                    self::link('Audit Logs', 'file-text', 'audit-logs'),
                    self::link('Settings', 'settings', 'admin.settings'),
                ]),
            ],
            User::ROLE_MANAGER => [
                $dashboard('manager.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Status & condition', 'status', 'operations.status'),
                    self::link('Employee assets', 'people', 'operations.people'),
                ]),
                $managerOperations,
                self::link('Consumables received', 'box', 'operations.my-consumables'),
                $reports,
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            User::ROLE_ASSET_CONTROLLER => [
                $dashboard('asset-controller.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Asset register', 'assets', 'operations.assets'),
                    self::link('Stock by model', 'layers', 'operations.stock-by-model'),
                    self::link('Register an asset', 'plus', 'operations.assets', ['fragment' => 'register-asset']),
                    self::link('Items', 'categories', 'operations.categories'),
                    self::link('Brands', 'tag', 'operations.brands'),
                    self::link('Suppliers', 'building', 'operations.suppliers'),
                    self::link('Problem types', 'alert', 'operations.problem-types'),
                    self::link('Consumable inventory', 'box', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports', 'operations.consumables.import.index']]),
                    self::link('Status & condition', 'status', 'operations.status'),
                ]),
                $dailyOperations,
                self::link('Verification', 'verification', 'operations.verification'),
                $disposalGroup,
                $adminReports,
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            User::ROLE_EMPLOYEE => [
                $dashboard('employee.dashboard'),
                self::link('My assigned assets', 'assets', 'employee.assets'),
                self::link('Consumables received', 'box', 'operations.my-consumables'),
                self::link('Notifications', 'notifications', 'employee.notifications', ['badge' => 'notifications']),
                self::group('Requests', 'requests', [
                    self::link('My requests', 'requests', 'employee.requests'),
                    self::link('My maintenance', 'maintenance', 'operations.my-maintenance'),
                ]),
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            User::ROLE_IT_TECHNICIAN => [
                $dashboard('it.dashboard'),
                $notifications,
                self::link('Maintenance', 'maintenance', 'operations.maintenance'),
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            User::ROLE_HR_ADMIN_STAFF => [
                self::link('Employee assets', 'people', 'operations.people'),
                self::link('My maintenance', 'maintenance', 'operations.my-maintenance'),
                $notifications,
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            User::ROLE_MANAGEMENT_VIEWER => [
                $dashboard('viewer.dashboard'),
                $notifications,
                self::link('Assets', 'assets', 'viewer.assets', ['active' => ['viewer.assets.show']]),
                self::link('Breakdown', 'categories', 'viewer.breakdown'),
                self::link('Reports', 'reports', 'operations.reports'),
            ],
            User::ROLE_FINANCE_OFFICER => [
                self::link('Purchases', 'purchases', 'operations.purchases'),
                $notifications,
                self::link('My maintenance', 'maintenance', 'operations.my-maintenance'),
                self::link('Consumable inventory', 'box', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports']]),
                self::link('Reports', 'reports', 'operations.reports'),
                self::link('Audit Logs', 'file-text', 'audit-logs'),
            ],
            default => [],
        };
        if (! in_array($role, [User::ROLE_EMPLOYEE, User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true) && in_array($role, User::ROLES, true)) {
            array_splice($menu, 1, 0, [self::link('My assigned assets', 'assets', 'employee.assets')]);
        }

        return $menu;
    }

    /**
     * Build the sidebar dynamically from a user's granted RBAC permissions.
     * Built-in Administrator keeps the complete administration sidebar; all other built-in
     * and custom roles immediately reflect Checkbox Matrix permission changes.
     *
     * @return list<array<string, mixed>>
     */
    private static function menuForUser(User $user): array
    {
        $role = $user->role?->slug;

        if ($role === User::ROLE_ADMIN) {
            return self::menuFor(User::ROLE_ADMIN);
        }

        $menu = [];
        $has = fn (string $permission): bool => $user->hasPermission($permission);
        $hasAny = fn (array $permissions): bool => $user->hasAnyPermission($permissions);

        // 1. Primary Dashboard (if this role has a dedicated portal dashboard)
        $portalDashboard = match ($role) {
            User::ROLE_MANAGER => self::link('Dashboard', 'dashboard', 'manager.dashboard'),
            User::ROLE_ASSET_CONTROLLER => self::link('Dashboard', 'dashboard', 'asset-controller.dashboard'),
            User::ROLE_EMPLOYEE => self::link('Dashboard', 'dashboard', 'employee.dashboard'),
            User::ROLE_IT_TECHNICIAN => self::link('Dashboard', 'dashboard', 'it.dashboard'),
            User::ROLE_MANAGEMENT_VIEWER => self::link('Dashboard', 'dashboard', 'viewer.dashboard'),
            default => $has('admin.manage') ? self::link('Dashboard', 'dashboard', 'admin.dashboard') : null,
        };
        if ($portalDashboard !== null) {
            $menu[] = $portalDashboard;
        }

        // 2. Personal workspace & notifications
        if (! in_array($role, [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true)) {
            $menu[] = self::link('My assigned assets', 'assets', 'employee.assets');
        }
        if (in_array($role, [User::ROLE_EMPLOYEE, User::ROLE_MANAGER], true)) {
            $menu[] = self::link('Consumables received', 'box', 'operations.my-consumables');
        }
        $menu[] = self::link(
            'Notifications',
            'notifications',
            $role === User::ROLE_EMPLOYEE ? 'employee.notifications' : 'operations.notifications',
            ['badge' => 'notifications'],
        );

        // 3. Assets & Master Data
        $assetItems = [];
        if ($has('assets.manage')) {
            $assetItems[] = self::link('Asset register', 'assets', 'operations.assets');
            $assetItems[] = self::link('Stock by model', 'layers', 'operations.stock-by-model');
            $assetItems[] = self::link('Items', 'categories', 'operations.categories');
            $assetItems[] = self::link('Brands', 'tag', 'operations.brands');
            $assetItems[] = self::link('Suppliers', 'building', 'operations.suppliers');
            $assetItems[] = self::link('Problem types', 'alert', 'operations.problem-types');
        } elseif ($role === User::ROLE_MANAGEMENT_VIEWER && $has('assets.view')) {
            $menu[] = self::link('Assets', 'assets', 'viewer.assets', ['active' => ['viewer.assets.show']]);
            $menu[] = self::link('Breakdown', 'categories', 'viewer.breakdown');
        } elseif ($has('maintenance.inspect')) {
            $assetItems[] = self::link('Maintainable assets', 'assets', 'it.assets', ['active' => ['it.assets.show']]);
        }

        if ($hasAny(['consumables.view', 'consumables.manage'])) {
            $assetItems[] = self::link('Consumable inventory', 'box', 'operations.consumables.index', [
                'active' => ['operations.consumables.show', 'operations.consumables.reports', 'operations.consumables.import.index'],
            ]);
        }
        if ($has('assets.status')) {
            $assetItems[] = self::link('Status & condition', 'status', 'operations.status');
        }
        if ($has('people.view')) {
            $assetItems[] = self::link('Employee assets', 'people', 'operations.people');
        }
        if ($assetItems !== []) {
            $menu[] = count($assetItems) === 1
                ? $assetItems[0]
                : self::group('Assets', 'assets', $assetItems);
        }

        // 4. Daily Operations (Assignments, Returns, Transfers, Requests, Maintenance)
        $dailyItems = [];
        if ($hasAny(['assignments.view', 'assignments.manage', 'returns.manage', 'transfers.manage', 'requests.review'])) {
            $dailyItems[] = self::link('Asset operations', 'assignments', 'operations.assignments', ['badge' => 'pendingRequests']);
        }
        if ($hasAny(['maintenance.view', 'maintenance.manage'])) {
            $dailyItems[] = self::link('Maintenance', 'maintenance', 'operations.maintenance');
        }
        if ($dailyItems !== []) {
            $menu[] = count($dailyItems) === 1
                ? $dailyItems[0]
                : self::group('Daily operations', 'assignments', $dailyItems);
        }

        // 5. Self-service Requests & Maintenance Reporting
        $selfItems = [];
        if ($has('requests.own') && ! $has('requests.review')) {
            $selfItems[] = self::link('My requests', 'requests', $role === User::ROLE_EMPLOYEE ? 'employee.requests' : 'operations.my-requests');
        }
        if ($has('maintenance.report') && ! $has('maintenance.manage')) {
            $selfItems[] = self::link('My maintenance', 'maintenance', 'operations.my-maintenance');
        }
        if ($selfItems !== []) {
            $menu[] = count($selfItems) === 1
                ? $selfItems[0]
                : self::group('Requests', 'requests', $selfItems);
        }

        // 6. Purchases, Verification & Disposals
        if ($has('purchases.manage')) {
            $menu[] = self::link('Purchases', 'purchases', 'operations.purchases', ['active' => ['operations.purchases.create']]);
        }
        if ($has('verification.manage')) {
            $menu[] = self::link('Verification', 'verification', 'operations.verification');
        }
        $disposalItems = [];
        if ($has('disposals.manage')) {
            $disposalItems[] = self::link('Disposals', 'disposals', 'operations.disposals');
        }
        if ($has('assets.manage')) {
            $disposalItems[] = self::link('Disposal methods', 'sliders', 'operations.disposal-methods');
            $disposalItems[] = self::link('Disposal reasons', 'file-text', 'operations.disposal-reasons');
        }
        if ($disposalItems !== []) {
            $menu[] = count($disposalItems) === 1
                ? $disposalItems[0]
                : self::group('Disposal', 'disposals', $disposalItems);
        }

        // 7. Reports & History
        if ($has('reports.view')) {
            if ($has('assets.manage')) {
                $menu[] = self::group('Reports', 'reports', [
                    self::link('Reports', 'reports', 'operations.analytics'),
                    self::link('Report records', 'file-text', 'operations.reports'),
                    self::link('Asset history', 'history', 'operations.history'),
                ]);
            } elseif ($role === User::ROLE_MANAGEMENT_VIEWER || $role === User::ROLE_FINANCE_OFFICER) {
                $menu[] = self::link('Reports', 'reports', 'operations.reports');
            } else {
                $menu[] = self::group('Reports', 'reports', [
                    self::link('Reports', 'reports', 'operations.reports'),
                    self::link('Asset history', 'history', 'operations.history'),
                ]);
            }
        }

        // 8. Administration & Audit Logs
        if ($has('admin.manage')) {
            $menu[] = self::group('Administration', 'settings', [
                self::link('Locations', 'locations', 'admin.locations'),
                self::link('Departments', 'departments', 'admin.departments'),
                self::link('Job titles', 'briefcase', 'admin.job-titles'),
                self::link('Employees', 'users', 'admin.users'),
                self::link('Roles & permissions', 'shield', 'admin.roles', ['active' => ['admin.roles.edit']]),
                self::link('Audit Logs', 'file-text', 'audit-logs'),
                self::link('Settings', 'settings', 'admin.settings'),
            ]);
        } elseif ($has('audit.view')) {
            $menu[] = self::link('Audit Logs', 'file-text', 'audit-logs');
        }

        return $menu;
    }

    /**
     * @param  array{params?: array<string, mixed>, fragment?: string, active?: list<string>, badge?: string}  $extra
     * @return array<string, mixed>
     */
    private static function link(string $label, string $icon, string $route, array $extra = []): array
    {
        return ['label' => $label, 'icon' => $icon, 'route' => $route, ...$extra];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return array{label: string, icon: string, items: list<array<string, mixed>>}
     */
    private static function group(string $label, string $icon, array $items): array
    {
        return ['label' => $label, 'icon' => $icon, 'items' => $items];
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, int>  $badges
     * @return array{type: 'link', label: string, icon: string, url: string, active: bool, badge: int|null}
     */
    private static function resolveLink(array $item, array $badges): array
    {
        return [
            'type' => 'link',
            'label' => $item['label'],
            'icon' => $item['icon'],
            'url' => route($item['route'], $item['params'] ?? []).(isset($item['fragment']) ? '#'.$item['fragment'] : ''),
            'active' => ! isset($item['fragment']) && request()->routeIs($item['route'], ...($item['active'] ?? [])),
            'badge' => isset($item['badge']) ? (($badges[$item['badge']] ?? 0) ?: null) : null,
        ];
    }

    /**
     * Count only the badges this menu actually shows.
     *
     * @param  list<array<string, mixed>>  $menu
     * @return array<string, int>
     */
    private static function badgeCounts(User $user, array $menu): array
    {
        $wanted = collect($menu)
            ->flatMap(fn (array $entry): array => $entry['items'] ?? [$entry])
            ->pluck('badge')->filter()->unique();
        $counts = [];

        if ($wanted->contains('notifications')) {
            $counts['notifications'] = $user->unreadNotifications()->count();
        }

        if ($wanted->contains('pendingDepartmentRequests')) {
            $departmentId = (int) $user->employee?->department_id;
            $counts['pendingDepartmentRequests'] = $departmentId < 1 ? 0 : AssetRequest::query()
                ->where('status', 'pending')
                ->whereHas('requester.employee', fn (Builder $query) => $query->where('department_id', $departmentId))
                ->count();
        }

        if ($wanted->contains('pendingOwnRequests')) {
            $counts['pendingOwnRequests'] = AssetRequest::query()
                ->where('requester_user_id', $user->id)
                ->where('status', 'pending')
                ->count();
        }

        if ($wanted->contains('pendingRequests')) {
            if ($user->isDepartmentScoped()) {
                $departmentId = $user->employee?->department_id;
                $counts['pendingRequests'] = $departmentId
                    ? AssetRequest::query()->where('status', 'pending')->where('department_id', (int) $departmentId)->count()
                    : 0;
            } elseif ($user->isOwnScoped()) {
                $counts['pendingRequests'] = AssetRequest::query()
                    ->where('requester_user_id', $user->id)
                    ->where('status', 'pending')
                    ->count();
            } else {
                $counts['pendingRequests'] = AssetRequest::query()->where('status', 'pending')->count();
            }
        }

        return $counts;
    }
}
