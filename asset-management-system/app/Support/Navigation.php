<?php

namespace App\Support;

use App\Models\AssetRequest;
use App\Models\SupportConversation;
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
        $menu = self::menuFor($user->role?->slug);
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
            self::link('Reports', 'reports', 'operations.analytics'),
            self::link('Report records', 'history', 'operations.reports'),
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
        $audit = self::group('Audit & disposal', 'verification', [
            self::link('Verification', 'verification', 'operations.verification'),
            self::link('Disposals', 'disposals', 'operations.disposals'),
        ]);

        $menu = match ($role) {
            User::ROLE_ADMIN => [
                $dashboard('admin.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Asset register', 'assets', 'operations.assets'),
                    self::link('Stock by model', 'assets', 'operations.stock-by-model'),
                    self::link('Items', 'categories', 'operations.categories'),
                    self::link('Brands', 'categories', 'operations.brands'),
                    self::link('Suppliers', 'purchases', 'operations.suppliers'),
                    self::link('Disposal methods', 'disposals', 'operations.disposal-methods'),
                    self::link('Consumable inventory', 'assets', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports', 'operations.consumables.import.index']]),
                    self::link('Status & condition', 'status', 'operations.status'),
                    self::link('Employee assets', 'people', 'operations.people'),
                ]),
                $dailyOperations,
                $purchasing,
                self::link('Disposal', 'disposals', 'operations.disposals'),
                $adminReports,
                self::group('Administration', 'settings', [
                    self::link('Locations', 'locations', 'admin.locations'),
                    self::link('Departments', 'departments', 'admin.departments'),
                    self::link('Job titles', 'people', 'admin.job-titles'),
                    self::link('Employees', 'users', 'admin.users'),
                    self::link('Audit Logs', 'history', 'audit-logs'),
                    self::link('Settings', 'settings', 'admin.settings'),
                ]),
                self::link('Support inbox', 'inbox', 'support.index', ['active' => ['support.show'], 'badge' => 'openSupport']),
            ],
            User::ROLE_MANAGER => [
                $dashboard('manager.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Status & condition', 'status', 'operations.status'),
                    self::link('Employee assets', 'people', 'operations.people'),
                ]),
                $managerOperations,
                self::link('Consumables received', 'assets', 'operations.my-consumables'),
                $reports,
                self::link('Audit Logs', 'history', 'audit-logs'),
            ],
            User::ROLE_ASSET_CONTROLLER => [
                $dashboard('asset-controller.dashboard'),
                $notifications,
                self::group('Assets', 'assets', [
                    self::link('Asset register', 'assets', 'operations.assets'),
                    self::link('Stock by model', 'assets', 'operations.stock-by-model'),
                    self::link('Register an asset', 'plus', 'operations.assets', ['fragment' => 'register-asset']),
                    self::link('Items', 'categories', 'operations.categories'),
                    self::link('Brands', 'categories', 'operations.brands'),
                    self::link('Suppliers', 'purchases', 'operations.suppliers'),
                    self::link('Disposal methods', 'disposals', 'operations.disposal-methods'),
                    self::link('Consumable inventory', 'assets', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports', 'operations.consumables.import.index']]),
                    self::link('Status & condition', 'status', 'operations.status'),
                ]),
                $dailyOperations,
                $audit,
                $adminReports,
                self::link('Audit Logs', 'history', 'audit-logs'),
            ],
            User::ROLE_EMPLOYEE => [
                $dashboard('employee.dashboard'),
                self::link('My assigned assets', 'assets', 'employee.assets'),
                self::link('Consumables received', 'assets', 'operations.my-consumables'),
                self::link('Notifications', 'notifications', 'employee.notifications', ['badge' => 'notifications']),
                self::group('Requests', 'requests', [
                    self::link('My requests', 'requests', 'employee.requests'),
                    self::link('My maintenance', 'maintenance', 'operations.my-maintenance'),
                ]),
                self::link('Audit Logs', 'history', 'audit-logs'),
            ],
            User::ROLE_IT_TECHNICIAN => [
                $dashboard('it.dashboard'),
                $notifications,
                self::link('Maintenance', 'maintenance', 'operations.maintenance'),
                self::link('Audit Logs', 'history', 'audit-logs'),
            ],
            User::ROLE_HR_ADMIN_STAFF => [
                self::link('Employee assets', 'people', 'operations.people'),
                self::link('My maintenance', 'maintenance', 'operations.my-maintenance'),
                $notifications,
                self::link('Audit Logs', 'history', 'audit-logs'),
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
                self::link('Consumable inventory', 'assets', 'operations.consumables.index', ['active' => ['operations.consumables.show', 'operations.consumables.reports']]),
                self::link('Reports', 'reports', 'operations.reports'),
                self::link('Audit Logs', 'history', 'audit-logs'),
            ],
            default => [],
        };
        if (! in_array($role, [User::ROLE_EMPLOYEE, User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER], true) && in_array($role, User::ROLES, true)) {
            array_splice($menu, 1, 0, [self::link('My assigned assets', 'assets', 'employee.assets')]);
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
            $counts['pendingRequests'] = AssetRequest::query()->where('status', 'pending')->count();
        }

        if ($wanted->contains('openSupport')) {
            $counts['openSupport'] = SupportConversation::query()->where('status', 'open')->count();
        }

        return $counts;
    }
}
