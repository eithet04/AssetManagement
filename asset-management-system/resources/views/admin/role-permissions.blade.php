@php
    $savedName = (string) $role->name;
    $savedDescription = (string) ($role->description ?? '');
    $savedScope = $role->effectiveDataScope();
    $savedModuleScopes = is_array($role->module_scopes) ? $role->module_scopes : [];

    $currentName = (string) old('name', $savedName);
    $currentDescription = (string) old('description', $savedDescription);
    $currentScope = (string) old('data_scope', $savedScope);
    $currentModuleScopes = is_array(old('module_scopes')) ? old('module_scopes') : $savedModuleScopes;

    $totalPermissions = $permissionsByModule->flatten()->count();

    $activeGrantedIds = $isProtectedAdmin
        ? $permissionsByModule->flatten()->pluck('id')->map(fn ($id) => (int) $id)->all()
        : array_map('intval', is_array(old('permissions')) ? old('permissions') : $grantedIds);

    $savedGrantedIds = $isProtectedAdmin
        ? $activeGrantedIds
        : array_map('intval', $grantedIds);

    $permMetaJson = [];
    foreach ($permissionsByModule as $moduleName => $modulePermissions) {
        foreach ($modulePermissions as $permission) {
            $ui = $permissionUiMeta[$permission->slug] ?? ['tier' => 3, 'requires' => null];
            $permMetaJson[(int) $permission->id] = [
                'id' => (int) $permission->id,
                'slug' => $permission->slug,
                'module' => $moduleName,
                'label' => $permission->label,
                'tier' => (int) $ui['tier'],
                'requires' => $ui['requires'],
            ];
        }
    }

    $baselineState = [
        'name' => $savedName,
        'description' => $savedDescription,
        'data_scope' => $savedScope,
        'module_scopes' => (object) $savedModuleScopes,
        'permissions' => array_values($savedGrantedIds),
    ];

    $moduleConfigJson = [];
    foreach ($permissionsByModule as $moduleName => $modulePermissions) {
        $meta = $moduleMeta[$moduleName] ?? ['description' => '', 'icon' => 'settings', 'tone' => 'slate', 'fixed_scope' => null];
        $tiers = $modulePermissions
            ->map(fn ($p) => (int) ($permissionUiMeta[$p->slug]['tier'] ?? 3))
            ->unique()
            ->sort()
            ->values()
            ->all();

        $moduleConfigJson[$moduleName] = [
            'name' => $moduleName,
            'fixed_scope' => $meta['fixed_scope'] ?? null,
            'tiers' => $tiers,
            'permission_ids' => $modulePermissions->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
        ];
    }

    // Open the first module by default so users immediately see individual permission ON/OFF switches.
    $defaultOpenModule = (string) ($permissionsByModule->keys()->first() ?? '');
@endphp

<x-layouts.app :title="$role->name.' · Permissions'" section="Administration">
    <div class="ui-page rbac-edit-shell">
        <div class="rbac-topbar">
            <div class="rbac-topbar-left">
                <a class="rbac-back-link" href="{{ route('admin.roles') }}" data-rbac-back>
                    <x-icon name="chevron-left" /> Roles
                </a>
                <span class="rbac-topbar-sep" aria-hidden="true">/</span>
                <h1>{{ $role->name }}</h1>
                <x-badge :tone="$role->is_system ? 'info' : 'success'">
                    {{ $role->is_system ? 'Built-in' : 'Custom' }}
                </x-badge>
            </div>
            <div class="rbac-topbar-meta">
                <span class="rbac-count-chip" data-rbac-total-chip>{{ count($activeGrantedIds) }} / {{ $totalPermissions }} enabled</span>
                <span class="rbac-user-pill">
                    <x-icon name="users" />
                    {{ number_format($role->users_count) }} {{ \Illuminate\Support\Str::plural('employee', $role->users_count) }}
                </span>
            </div>
        </div>

        <x-flash-messages />

        <div class="rbac-tabs" role="tablist" aria-label="Role sections">
            <button class="rbac-tab is-active" type="button" role="tab" aria-selected="true" data-edit-tab="permissions">
                Permissions
            </button>
            <button class="rbac-tab" type="button" role="tab" aria-selected="false" data-edit-tab="employees">
                Employees ({{ number_format($role->users_count) }})
            </button>
            <button class="rbac-tab" type="button" role="tab" aria-selected="false" data-edit-tab="history">
                History
            </button>
        </div>

        {{-- Permissions tab --}}
        <section data-edit-panel="permissions" role="tabpanel">
            @if ($isProtectedAdmin)
                <x-alert tone="info" class="rbac-lock-banner">
                    Administrator always has full access (read-only). Use Create role → Start from Administrator to make a smaller role.
                </x-alert>
            @endif

            <form method="POST" action="{{ route('admin.roles.update', $role) }}" id="rbac-edit-form" class="rbac-edit-form">
                @csrf
                @method('PUT')

                {{-- Hidden fields preserve existing name & description without cluttering this page --}}
                @if (! $role->is_system)
                    <input type="hidden" name="name" value="{{ $currentName }}">
                @endif
                <input type="hidden" name="description" value="{{ $currentDescription }}">

                {{-- Single clean toolbar row: Default scope + Search + Quick actions --}}
                <div class="rbac-toolbar">
                    <div class="rbac-default-scope-bar">
                        <label for="role-data-scope">Default scope</label>
                        <select
                            id="role-data-scope"
                            name="data_scope"
                            class="ui-control rbac-ctl"
                            @disabled($isProtectedAdmin)
                            data-rbac-default-scope
                        >
                            @foreach ($scopeOptions as $scopeValue => $scopeLabel)
                                <option value="{{ $scopeValue }}" @selected($currentScope === $scopeValue)>
                                    {{ $scopeLabel }}
                                </option>
                            @endforeach
                        </select>
                        @if ($isProtectedAdmin)
                            <input type="hidden" name="data_scope" value="{{ \App\Models\Role::SCOPE_ALL }}">
                        @endif
                    </div>

                    <div class="rbac-search-box">
                        <x-icon name="search" />
                        <input
                            type="search"
                            class="rbac-search-input"
                            placeholder="Search permissions…"
                            aria-label="Search permissions"
                            data-rbac-search
                        >
                    </div>

                    @if (! $isProtectedAdmin)
                        <div class="rbac-toolbar-actions">
                            <button class="ui-btn ui-btn-secondary ui-btn-sm" type="button" data-rbac-enable-all>Enable all</button>
                            <button class="ui-btn ui-btn-ghost ui-btn-sm" type="button" data-rbac-clear-all>Clear all</button>
                        </div>
                    @endif
                </div>

                {{-- Full-width compact module matrix (zero horizontal scroll) --}}
                <div class="ui-card rbac-accordion" data-rbac-accordion>
                    <div class="rbac-col-head" aria-hidden="true">
                        <span>Module</span>
                        <span>Access level</span>
                        <span></span>
                    </div>

                    @foreach ($permissionsByModule as $moduleName => $modulePermissions)
                        @php
                            $meta = $moduleMeta[$moduleName] ?? ['description' => '', 'icon' => 'settings', 'tone' => 'slate', 'fixed_scope' => null];
                            $modPermIds = $modulePermissions->pluck('id')->map(fn ($id) => (int) $id)->all();
                            $enabledInMod = count(array_intersect($modPermIds, $activeGrantedIds));
                            $totalInMod = count($modPermIds);
                            $isDefaultOpen = $moduleName === $defaultOpenModule;
                            $uniqueTiers = $modulePermissions
                                ->map(fn ($p) => (int) ($permissionUiMeta[$p->slug]['tier'] ?? 3))
                                ->unique()
                                ->sort()
                                ->values()
                                ->all();
                        @endphp
                        <div class="rbac-mod {{ $isDefaultOpen ? 'is-open' : '' }}" data-rbac-mod="{{ $moduleName }}">
                            <div class="rbac-mod-head">
                                <button
                                    class="rbac-mod-exp"
                                    type="button"
                                    aria-expanded="{{ $isDefaultOpen ? 'true' : 'false' }}"
                                    data-rbac-expand="{{ $moduleName }}"
                                >
                                    <span class="rbac-mod-icon is-{{ $meta['tone'] }}" aria-hidden="true">
                                        <x-icon :name="$meta['icon']" />
                                    </span>
                                    <span class="rbac-mod-name" title="{{ $meta['description'] }}">
                                        <strong>{{ $moduleName }}</strong>
                                        <span class="rbac-mod-pill" data-rbac-mod-count="{{ $moduleName }}">{{ $enabledInMod }}/{{ $totalInMod }}</span>
                                    </span>
                                </button>

                                <div class="rbac-seg" role="group" aria-label="{{ $moduleName }} access level" data-rbac-seg="{{ $moduleName }}">
                                    <button
                                        type="button"
                                        data-rbac-tier-btn="{{ $moduleName }}:0"
                                        aria-pressed="false"
                                        @disabled($isProtectedAdmin)
                                    >None</button>
                                    @foreach ($uniqueTiers as $tierNum)
                                        @php
                                            $cumCount = $modulePermissions->filter(fn ($p) => (int) ($permissionUiMeta[$p->slug]['tier'] ?? 3) <= $tierNum)->count();
                                            $effectiveTier = $cumCount === $totalInMod ? 3 : $tierNum;
                                        @endphp
                                        <button
                                            type="button"
                                            data-rbac-tier-btn="{{ $moduleName }}:{{ $effectiveTier }}"
                                            aria-pressed="false"
                                            @disabled($isProtectedAdmin)
                                        >{{ $tierLabels[$effectiveTier] ?? 'Full' }}</button>
                                    @endforeach
                                    <button
                                        type="button"
                                        class="is-custom"
                                        data-rbac-custom-badge="{{ $moduleName }}"
                                        disabled
                                        hidden
                                    >Custom</button>
                                </div>

                                <button
                                    type="button"
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn rbac-details-btn"
                                    aria-expanded="{{ $isDefaultOpen ? 'true' : 'false' }}"
                                    aria-label="{{ $isDefaultOpen ? 'Hide' : 'Show' }} {{ $moduleName }} permissions"
                                    title="{{ $isDefaultOpen ? 'Hide permissions' : 'Show permissions' }}"
                                    data-rbac-expand="{{ $moduleName }}"
                                    data-rbac-expand-icon="{{ $moduleName }}"
                                >
                                    <span class="rbac-mod-chev" aria-hidden="true"><x-icon name="chevron-right" /></span>
                                </button>
                            </div>

                            <div class="rbac-mod-body" data-rbac-mod-body="{{ $moduleName }}" @if (! $isDefaultOpen) hidden @endif>
                                <div class="rbac-perm-grid">
                                    @foreach ($modulePermissions as $permission)
                                        @php
                                            $permId = (int) $permission->id;
                                            $isChecked = in_array($permId, $activeGrantedIds, true);
                                        @endphp
                                        <label
                                            class="rbac-perm-tile {{ $isChecked ? 'is-on' : '' }}"
                                            data-rbac-perm-row="{{ $permId }}"
                                            data-search="{{ mb_strtolower($moduleName.' '.$permission->label.' '.($permission->description ?? '')) }}"
                                            @if (filled($permission->description)) title="{{ $permission->description }}" @endif
                                        >
                                            <span class="rbac-perm-label">{{ $permission->label }}</span>
                                            <span class="rbac-switch">
                                                <input
                                                    type="checkbox"
                                                    name="permissions[]"
                                                    value="{{ $permId }}"
                                                    data-rbac-perm="{{ $permId }}"
                                                    data-rbac-perm-module="{{ $moduleName }}"
                                                    data-rbac-perm-slug="{{ $permission->slug }}"
                                                    @checked($isChecked)
                                                    @disabled($isProtectedAdmin)
                                                >
                                                <span class="rbac-switch-track" aria-hidden="true"></span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>

                <div class="ui-card rbac-empty-search" data-rbac-empty hidden>
                    No permissions match this search.
                </div>

                {{-- Sticky slim save bar (only shown when unsaved changes > 0) --}}
                @if (! $isProtectedAdmin)
                    <div class="rbac-save-bar" data-rbac-save-bar hidden>
                        <div class="rbac-save-bar-inner">
                            <div class="rbac-save-bar-info">
                                <strong data-rbac-unsaved-label>0 unsaved changes</strong>
                                <span class="ui-cell-sub">Affects {{ number_format($role->users_count) }} {{ \Illuminate\Support\Str::plural('employee', $role->users_count) }}</span>
                            </div>
                            <div class="rbac-save-bar-actions">
                                <button class="ui-btn ui-btn-secondary ui-btn-sm" type="button" data-rbac-discard>Discard</button>
                                <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-rbac-review>Review changes</button>
                            </div>
                        </div>
                    </div>
                @endif
            </form>
        </section>

        {{-- Employees tab --}}
        <section data-edit-panel="employees" role="tabpanel" hidden>
            <x-table caption="Employees assigned to this role" class="rbac-sub-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <th>Department</th>
                        <th>Job title</th>
                        <th style="width: 100px;">Status</th>
                        <th style="width: 90px;">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($roleEmployees as $member)
                        <tr>
                            <td>
                                <span class="ui-cell-main">{{ $member->name }}</span>
                                <div class="ui-cell-sub">{{ $member->email }}</div>
                            </td>
                            <td>{{ $member->employee?->department?->name ?? '—' }}</td>
                            <td>{{ $member->employee?->jobTitle?->name ?? '—' }}</td>
                            <td>
                                <x-badge :tone="$member->is_active ? 'success' : 'neutral'">
                                    {{ $member->is_active ? 'Active' : 'Inactive' }}
                                </x-badge>
                            </td>
                            <td>
                                <a class="ui-btn ui-btn-ghost ui-btn-sm" href="{{ route('admin.users') }}">Manage</a>
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="5" title="No employees currently have this role." />
                    @endforelse
                </tbody>
            </x-table>
        </section>

        {{-- History tab --}}
        <section data-edit-panel="history" role="tabpanel" hidden>
            <x-table caption="Role change history" class="rbac-sub-table">
                <thead>
                    <tr>
                        <th style="width: 120px;">Date</th>
                        <th style="width: 160px;">Updated by</th>
                        <th>Changes</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($roleHistory as $entry)
                        @php
                            $entryChanges = is_array($entry->details['changes'] ?? null) ? $entry->details['changes'] : [];
                        @endphp
                        <tr>
                            <td class="rbac-history-date">{{ $entry->created_at?->format('M j, Y') ?? '—' }}</td>
                            <td>{{ $entry->actor?->name ?? $entry->actor_name ?? 'System' }}</td>
                            <td>
                                @if ($entryChanges !== [])
                                    <ul class="rbac-history-list">
                                        @foreach ($entryChanges as $change)
                                            @php
                                                $type = (string) ($change['type'] ?? 'Changed');
                                                $tone = match ($type) {
                                                    'Added' => 'success',
                                                    'Removed' => 'danger',
                                                    default => 'info',
                                                };
                                            @endphp
                                            <li>
                                                <x-badge :tone="$tone">{{ $type }}</x-badge>
                                                <span>{{ $change['label'] ?? '' }}</span>
                                            </li>
                                        @endforeach
                                    </ul>
                                @else
                                    <span>{{ $entry->description }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="3" title="No changes recorded yet." />
                    @endforelse
                </tbody>
            </x-table>
        </section>
    </div>

    @if (! $isProtectedAdmin)
        <dialog class="rbac-review-dialog" data-rbac-review-dialog aria-labelledby="rbac-review-title">
            <div class="rbac-review-header">
                <div class="rbac-review-head-left">
                    <span class="rbac-review-icon" aria-hidden="true">
                        <x-icon name="shield" />
                    </span>
                    <div>
                        <h2 id="rbac-review-title">Review changes</h2>
                        <p class="rbac-review-sub">{{ $role->name }} · <span data-rbac-review-count>0 changes</span></p>
                    </div>
                </div>
                <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn" type="button" data-rbac-review-close aria-label="Close">
                    <x-icon name="close" />
                </button>
            </div>

            <div class="rbac-review-body">
                <div class="rbac-review-impact">
                    <x-icon name="users" />
                    <span>This affects <strong>{{ number_format($role->users_count) }} {{ \Illuminate\Support\Str::plural('employee', $role->users_count) }}</strong> immediately after saving.</span>
                </div>
                <div class="rbac-review-list" data-rbac-review-list></div>
            </div>

            <div class="rbac-review-footer">
                <button class="ui-btn ui-btn-secondary ui-btn-sm" type="button" data-rbac-review-close>Keep editing</button>
                <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-rbac-confirm-save>
                    <x-icon name="check-circle" /> Save changes
                </button>
            </div>
        </dialog>
    @endif
</x-layouts.app>

<style>
    .rbac-edit-shell {
        width: 100%;
        padding-bottom: 16px;
    }

    /* Compact breadcrumb header */
    .rbac-topbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 6px;
        flex-wrap: wrap;
    }
    .rbac-topbar-left {
        display: flex;
        align-items: center;
        gap: 8px;
        flex-wrap: wrap;
    }
    .rbac-topbar-meta {
        display: flex;
        align-items: center;
        gap: 8px;
    }
    .rbac-back-link {
        display: inline-flex;
        align-items: center;
        gap: 2px;
        color: var(--color-muted);
        font-size: 0.84rem;
        font-weight: 600;
        text-decoration: none;
        padding: 2px 6px 2px 2px;
        border-radius: 6px;
    }
    .rbac-back-link:hover { background: var(--color-surface); color: var(--color-ink); }
    .rbac-back-link .icon { width: 15px; height: 15px; }
    .rbac-topbar-sep { color: var(--color-subtle); font-size: 0.85rem; }
    .rbac-topbar h1 {
        margin: 0;
        font-size: 1.25rem;
        font-weight: 700;
        letter-spacing: -0.02em;
        color: var(--color-ink);
    }
    .rbac-count-chip {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.76rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .rbac-user-pill {
        display: inline-flex;
        align-items: center;
        gap: 5px;
        padding: 3px 10px;
        border-radius: 999px;
        border: 1px solid var(--color-border);
        background: var(--color-surface);
        color: var(--color-muted);
        font-size: 0.76rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
    }
    .rbac-user-pill .icon { width: 13px; height: 13px; }

    /* Compact tabs */
    .rbac-tabs {
        display: flex;
        align-items: center;
        gap: 18px;
        border-bottom: 1px solid var(--color-border);
        margin-bottom: 10px;
    }
    .rbac-tab {
        border: 0;
        border-bottom: 2px solid transparent;
        background: transparent;
        color: var(--color-muted);
        font: inherit;
        font-size: 0.86rem;
        font-weight: 600;
        padding: 6px 0;
        margin-bottom: -1px;
        cursor: pointer;
    }
    .rbac-tab:hover { color: var(--color-ink); }
    .rbac-tab.is-active {
        color: var(--color-primary);
        border-bottom-color: var(--color-primary);
    }

    .rbac-lock-banner { margin-bottom: 10px; padding: 8px 12px; font-size: 0.82rem; }
    .rbac-edit-form { display: grid; gap: 10px; }

    /* Single clean toolbar row */
    .rbac-toolbar {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        flex-wrap: wrap;
        padding: 8px 12px;
        border: 1px solid var(--color-border);
        border-radius: 12px;
        background: var(--color-surface);
    }
    .rbac-default-scope-bar {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        flex-shrink: 0;
    }
    .rbac-default-scope-bar label {
        font-size: 0.78rem;
        font-weight: 600;
        color: var(--color-muted);
        white-space: nowrap;
    }
    .rbac-ctl { width: 142px; height: 32px; padding: 4px 8px; font-size: 0.8rem; }
    .rbac-search-box {
        flex: 1 1 200px;
        display: flex;
        align-items: center;
        gap: 7px;
        padding: 0 10px;
        height: 32px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface-muted);
        color: var(--color-subtle);
    }
    .rbac-search-box .icon { width: 14px; height: 14px; flex-shrink: 0; }
    .rbac-search-input {
        width: 100%;
        border: 0;
        outline: 0;
        background: transparent;
        font: inherit;
        font-size: 0.82rem;
        color: var(--color-ink);
    }
    .rbac-toolbar-actions { display: flex; align-items: center; gap: 4px; flex-shrink: 0; }

    /* Full-width compact module accordion */
    .rbac-accordion {
        padding: 0;
        border-radius: 12px;
        overflow: hidden;
    }
    .rbac-col-head,
    .rbac-mod-head {
        display: grid;
        grid-template-columns: minmax(180px, 1fr) 268px 44px;
        gap: 12px;
        align-items: center;
        padding: 9px 14px;
    }
    .rbac-col-head {
        background: var(--color-surface-muted);
        border-bottom: 1px solid var(--color-border);
        font-size: 0.67rem;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.055em;
        color: var(--color-muted);
        padding-top: 7px;
        padding-bottom: 7px;
    }
    .rbac-col-head span:nth-child(2) { text-align: left; }
    .rbac-col-head span:last-child { text-align: right; }

    .rbac-mod { border-top: 1px solid var(--color-border); }
    .rbac-mod:first-of-type { border-top: 0; }
    .rbac-mod-head { background: var(--color-surface); transition: background-color 0.12s ease; }
    .rbac-mod-head:hover { background: color-mix(in srgb, var(--color-surface-muted) 55%, var(--color-surface)); }
    .rbac-mod.is-open > .rbac-mod-head { background: color-mix(in srgb, var(--color-primary-soft) 35%, var(--color-surface)); }

    .rbac-mod-exp {
        border: 0;
        background: transparent;
        padding: 0;
        display: flex;
        align-items: center;
        gap: 8px;
        text-align: left;
        cursor: pointer;
        min-width: 0;
        font: inherit;
        color: var(--color-ink);
    }
    .rbac-mod-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 26px;
        height: 26px;
        border-radius: 7px;
        flex-shrink: 0;
    }
    .rbac-mod-icon .icon { width: 13px; height: 13px; }
    .rbac-mod-icon.is-blue { background: #e8f1ff; color: #1d4ed8; }
    .rbac-mod-icon.is-indigo { background: #eef2ff; color: #4338ca; }
    .rbac-mod-icon.is-amber { background: #fef3c7; color: #b45309; }
    .rbac-mod-icon.is-emerald { background: #d1fae5; color: #047857; }
    .rbac-mod-icon.is-rose { background: #ffe4e6; color: #be123c; }
    .rbac-mod-icon.is-violet { background: #f3e8ff; color: #7e22ce; }
    .rbac-mod-icon.is-slate { background: #e2e8f0; color: #334155; }

    .rbac-mod-name {
        display: flex;
        align-items: center;
        gap: 7px;
        min-width: 0;
    }
    .rbac-mod-name strong {
        font-size: 0.86rem;
        font-weight: 650;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .rbac-mod-pill {
        font-size: 0.69rem;
        font-weight: 700;
        color: var(--color-muted);
        background: var(--color-surface-muted);
        border-radius: 999px;
        padding: 1px 6px;
        font-variant-numeric: tabular-nums;
        flex-shrink: 0;
    }

    /* Compact segmented tier buttons */
    .rbac-seg {
        display: inline-flex;
        justify-self: start;
        background: var(--color-surface-muted);
        border: 1px solid var(--color-border);
        border-radius: 8px;
        padding: 2px;
        gap: 1px;
        white-space: nowrap;
    }
    .rbac-seg button {
        border: 0;
        background: transparent;
        border-radius: 6px;
        padding: 3px 8px;
        font: inherit;
        font-size: 0.74rem;
        font-weight: 600;
        color: var(--color-muted);
        cursor: pointer;
    }
    .rbac-seg button:hover:not(:disabled):not(.is-active) { color: var(--color-ink); }
    .rbac-seg button.is-active {
        background: var(--color-surface);
        color: var(--color-primary-ink);
        box-shadow: 0 1px 2px rgb(15 23 42 / 14%);
    }
    .rbac-seg button.is-custom {
        background: #fff6e0;
        color: #8a5300;
    }
    .rbac-seg button:disabled { cursor: default; }

    /* Consistent Axora icon expand/collapse button */
    .rbac-details-btn { justify-self: end; }
    .rbac-mod-chev { display: inline-flex; transition: transform 0.14s ease; }
    .rbac-mod-chev .icon { width: 15px; height: 15px; }
    .rbac-mod.is-open .rbac-mod-chev { transform: rotate(90deg); }

    /* Compact multi-column ON/OFF toggle grid */
    .rbac-mod-body {
        background: color-mix(in srgb, var(--color-surface-muted) 65%, var(--color-surface));
        border-top: 1px solid var(--color-border);
        padding: 8px 12px 10px 46px;
    }
    .rbac-perm-grid {
        display: grid;
        grid-template-columns: repeat(auto-fill, minmax(225px, 1fr));
        gap: 6px;
    }
    .rbac-perm-tile {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 7px 10px;
        border: 1px solid var(--color-border);
        border-radius: 8px;
        background: var(--color-surface);
        cursor: pointer;
        transition: border-color 0.12s ease, background-color 0.12s ease;
    }
    .rbac-perm-tile:hover { border-color: var(--color-border-strong, #cbd5e1); }
    .rbac-perm-tile.is-on {
        border-color: color-mix(in srgb, var(--color-primary) 40%, var(--color-border));
        background: color-mix(in srgb, var(--color-primary-soft) 50%, var(--color-surface));
    }
    .rbac-perm-tile.is-changed {
        box-shadow: inset 3px 0 0 var(--color-primary);
    }
    .rbac-perm-label {
        font-size: 0.78rem;
        font-weight: 500;
        color: var(--color-ink);
        line-height: 1.25;
    }
    .rbac-perm-tile.is-on .rbac-perm-label { font-weight: 600; }

    /* Toggle switch */
    .rbac-switch { position: relative; display: inline-flex; align-items: center; flex-shrink: 0; }
    .rbac-switch input {
        position: absolute;
        opacity: 0;
        width: 32px;
        height: 18px;
        margin: 0;
        cursor: pointer;
    }
    .rbac-switch-track {
        width: 32px;
        height: 18px;
        border-radius: 999px;
        background: var(--color-border-strong, #cbd5e1);
        position: relative;
        transition: background-color 0.14s ease;
    }
    .rbac-switch-track::after {
        content: '';
        position: absolute;
        top: 2px;
        left: 2px;
        width: 14px;
        height: 14px;
        border-radius: 50%;
        background: #fff;
        box-shadow: 0 1px 2px rgb(15 23 42 / 25%);
        transition: transform 0.14s ease;
    }
    .rbac-switch input:checked + .rbac-switch-track { background: var(--color-primary); }
    .rbac-switch input:checked + .rbac-switch-track::after { transform: translateX(14px); }
    .rbac-switch input:disabled + .rbac-switch-track { opacity: 0.65; cursor: default; }

    .rbac-empty-search {
        padding: 18px;
        text-align: center;
        color: var(--color-muted);
        font-size: 0.84rem;
        border-radius: 12px;
    }

    /* Slim sticky save bar */
    .rbac-save-bar {
        position: sticky;
        bottom: 10px;
        z-index: 30;
        background: var(--color-surface);
        border: 1px solid var(--color-border-strong, var(--color-border));
        border-radius: 12px;
        box-shadow: 0 10px 28px rgb(15 23 42 / 14%);
        padding: 9px 14px;
    }
    .rbac-save-bar-inner {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        flex-wrap: wrap;
    }
    .rbac-save-bar-info { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
    .rbac-save-bar-info strong { font-size: 0.86rem; color: var(--color-ink); }
    .rbac-save-bar-actions { display: flex; align-items: center; gap: 6px; }

    /* Centered Axora-styled review modal */
    .rbac-review-dialog {
        position: fixed;
        inset: 0;
        margin: auto;
        border: 1px solid var(--color-border);
        border-radius: 16px;
        padding: 0;
        width: min(480px, calc(100vw - 32px));
        max-height: calc(100vh - 48px);
        background: var(--color-surface);
        color: var(--color-ink);
        box-shadow: 0 24px 64px rgb(15 23 42 / 26%), 0 4px 16px rgb(15 23 42 / 8%);
        overflow: hidden;
    }
    .rbac-review-dialog[open] {
        display: flex;
        flex-direction: column;
        animation: rbac-modal-in 0.16s ease-out;
    }
    @keyframes rbac-modal-in {
        from { opacity: 0; transform: translateY(6px) scale(0.98); }
        to { opacity: 1; transform: translateY(0) scale(1); }
    }
    .rbac-review-dialog::backdrop {
        background: rgb(15 23 42 / 46%);
        backdrop-filter: blur(2px);
    }
    .rbac-review-header {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding: 16px 20px;
        border-bottom: 1px solid var(--color-border);
    }
    .rbac-review-head-left {
        display: flex;
        align-items: center;
        gap: 12px;
        min-width: 0;
    }
    .rbac-review-icon {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        width: 36px;
        height: 36px;
        border-radius: 10px;
        background: var(--color-primary-soft);
        color: var(--color-primary);
        flex-shrink: 0;
    }
    .rbac-review-icon .icon { width: 18px; height: 18px; }
    .rbac-review-header h2 {
        margin: 0;
        font-size: 1.02rem;
        font-weight: 700;
        letter-spacing: -0.015em;
        color: var(--color-ink);
    }
    .rbac-review-sub {
        margin: 2px 0 0;
        font-size: 0.78rem;
        color: var(--color-muted);
    }
    .rbac-review-body {
        padding: 16px 20px;
        display: grid;
        gap: 12px;
        overflow-y: auto;
    }
    .rbac-review-impact {
        display: flex;
        align-items: center;
        gap: 9px;
        padding: 10px 12px;
        border-radius: 10px;
        border: 1px solid color-mix(in srgb, var(--color-primary) 20%, transparent);
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.82rem;
        line-height: 1.35;
    }
    .rbac-review-impact .icon { width: 16px; height: 16px; flex-shrink: 0; }
    .rbac-review-list {
        max-height: 38vh;
        overflow-y: auto;
        border: 1px solid var(--color-border);
        border-radius: 10px;
        background: var(--color-surface);
    }
    .rbac-review-row {
        display: flex;
        align-items: center;
        gap: 10px;
        font-size: 0.83rem;
        color: var(--color-ink);
        padding: 9px 12px;
        border-bottom: 1px solid var(--color-border);
    }
    .rbac-review-row:last-child { border-bottom: 0; }
    .rbac-review-row .ui-badge { flex-shrink: 0; min-width: 68px; justify-content: center; }
    .rbac-review-footer {
        display: flex;
        align-items: center;
        justify-content: flex-end;
        gap: 8px;
        padding: 12px 20px;
        border-top: 1px solid var(--color-border);
        background: var(--color-surface-muted);
    }

    /* Sub-tables */
    .rbac-sub-table { border-radius: 12px; }
    .rbac-sub-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.68rem;
        letter-spacing: 0.05em;
        padding: 8px 12px;
    }
    .rbac-sub-table .ui-table td { padding: 8px 12px; vertical-align: middle; }
    .rbac-history-date { white-space: nowrap; font-weight: 600; }
    .rbac-history-list { list-style: none; margin: 0; padding: 0; display: grid; gap: 4px; }
    .rbac-history-list li { display: flex; align-items: center; gap: 6px; font-size: 0.8rem; }

    @media (max-width: 960px) {
        .rbac-col-head { display: none; }
        .rbac-mod-head { grid-template-columns: minmax(0, 1fr) auto; gap: 8px; }
        .rbac-seg { grid-column: 1 / -1; justify-self: start; }
        .rbac-mod-body { padding-left: 12px; }
    }
    @media (max-width: 720px) {
        .rbac-toolbar { align-items: stretch; }
        .rbac-default-scope-bar { justify-content: space-between; }
    }
</style>

<script>
(() => {
    const isLocked = @json($isProtectedAdmin);
    const scopeLabels = @json($scopeOptions);
    const defaultOpenModule = @json($defaultOpenModule);
    const baseline = @json($baselineState);
    const permMeta = @json($permMetaJson);
    const moduleConfigs = @json($moduleConfigJson);

    const form = document.getElementById('rbac-edit-form');
    const nameInput = document.querySelector('[data-rbac-name]');
    const descInput = document.querySelector('[data-rbac-description]');
    const defaultScopeSelect = document.querySelector('[data-rbac-default-scope]');
    const searchInput = document.querySelector('[data-rbac-search]');
    const emptyState = document.querySelector('[data-rbac-empty]');
    const totalChip = document.querySelector('[data-rbac-total-chip]');
    const saveBar = document.querySelector('[data-rbac-save-bar]');
    const unsavedLabel = document.querySelector('[data-rbac-unsaved-label]');
    const reviewDialog = document.querySelector('[data-rbac-review-dialog]');
    const reviewList = document.querySelector('[data-rbac-review-list]');
    const backLink = document.querySelector('[data-rbac-back]');

    const permCheckboxes = [...document.querySelectorAll('[data-rbac-perm]')];
    const permBySlug = {};
    Object.values(permMeta).forEach((p) => { permBySlug[p.slug] = p; });

    const baselineSet = new Set((baseline.permissions || []).map(Number));
    const expandedModules = new Set(defaultOpenModule ? [defaultOpenModule] : []);

    // Edit tabs
    const editTabs = [...document.querySelectorAll('[data-edit-tab]')];
    const editPanels = [...document.querySelectorAll('[data-edit-panel]')];
    editTabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            const target = tab.dataset.editTab;
            editTabs.forEach((t) => {
                const active = t.dataset.editTab === target;
                t.classList.toggle('is-active', active);
                t.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            editPanels.forEach((panel) => {
                panel.hidden = panel.dataset.editPanel !== target;
            });
        });
    });

    const getCheckbox = (permId) => document.querySelector(`[data-rbac-perm="${permId}"]`);
    const getCheckedIds = () => new Set(permCheckboxes.filter((cb) => cb.checked).map((cb) => Number(cb.value)));

    const getModuleLevel = (moduleName, checkedSet) => {
        const cfg = moduleConfigs[moduleName];
        if (!cfg || !cfg.permission_ids.length) return 0;

        const enabledIds = cfg.permission_ids.filter((id) => checkedSet.has(id)).sort((a, b) => a - b);
        if (!enabledIds.length) return 0;

        for (const tier of [1, 2, 3]) {
            const tierIds = cfg.permission_ids
                .filter((id) => (permMeta[id]?.tier ?? 3) <= tier)
                .sort((a, b) => a - b);

            if (!tierIds.length) continue;
            if (tierIds.length === enabledIds.length && tierIds.every((id, i) => id === enabledIds[i])) {
                return tierIds.length === cfg.permission_ids.length ? 3 : tier;
            }
        }
        return -1;
    };

    const computeDiff = () => {
        if (isLocked) return [];
        const changes = [];
        const checkedSet = getCheckedIds();

        if (nameInput && nameInput.value.trim() !== baseline.name) {
            changes.push({ type: 'Changed', label: `Role name: ${baseline.name} → ${nameInput.value.trim() || '(empty)'}` });
        }
        if (descInput && descInput.value.trim() !== (baseline.description || '')) {
            changes.push({ type: 'Changed', label: 'Description updated' });
        }
        const curDefault = defaultScopeSelect ? defaultScopeSelect.value : baseline.data_scope;
        if (curDefault !== baseline.data_scope) {
            changes.push({
                type: 'Changed',
                label: `Default scope: ${scopeLabels[baseline.data_scope] || baseline.data_scope} → ${scopeLabels[curDefault] || curDefault}`,
            });
        }

        permCheckboxes.forEach((cb) => {
            const id = Number(cb.value);
            if (baselineSet.has(id) !== checkedSet.has(id)) {
                const meta = permMeta[id];
                changes.push({
                    type: checkedSet.has(id) ? 'Added' : 'Removed',
                    label: `${meta.module}: ${meta.label}`,
                });
            }
        });

        return changes;
    };

    const escapeHtml = (str) => String(str).replace(/[&<>"]/g, (ch) => (
        { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[ch]
    ));

    const setExpanded = (moduleName, isOpen) => {
        const modEl = document.querySelector(`[data-rbac-mod="${moduleName}"]`);
        const body = document.querySelector(`[data-rbac-mod-body="${moduleName}"]`);
        const iconBtn = document.querySelector(`[data-rbac-expand-icon="${moduleName}"]`);
        if (!modEl || !body) return;
        modEl.classList.toggle('is-open', isOpen);
        modEl.querySelectorAll('[data-rbac-expand]').forEach((btn) => {
            btn.setAttribute('aria-expanded', isOpen ? 'true' : 'false');
        });
        body.hidden = !isOpen;
        if (iconBtn) {
            iconBtn.setAttribute('aria-label', `${isOpen ? 'Hide' : 'Show'} ${moduleName} permissions`);
            iconBtn.setAttribute('title', isOpen ? 'Hide permissions' : 'Show permissions');
        }
    };

    const refreshUi = () => {
        const checkedSet = getCheckedIds();
        if (totalChip) totalChip.textContent = `${checkedSet.size} / ${permCheckboxes.length} enabled`;

        Object.keys(moduleConfigs).forEach((moduleName) => {
            const cfg = moduleConfigs[moduleName];
            const enabledCount = cfg.permission_ids.filter((id) => checkedSet.has(id)).length;
            const totalCount = cfg.permission_ids.length;
            const level = getModuleLevel(moduleName, checkedSet);

            const countEl = document.querySelector(`[data-rbac-mod-count="${moduleName}"]`);
            if (countEl) countEl.textContent = `${enabledCount}/${totalCount}`;

            const seg = document.querySelector(`[data-rbac-seg="${moduleName}"]`);
            if (seg) {
                seg.querySelectorAll('[data-rbac-tier-btn]').forEach((btn) => {
                    const btnTier = Number(btn.dataset.rbacTierBtn.split(':')[1]);
                    const active = level === btnTier;
                    btn.classList.toggle('is-active', active);
                    btn.setAttribute('aria-pressed', active ? 'true' : 'false');
                });
                const customBadge = seg.querySelector(`[data-rbac-custom-badge="${moduleName}"]`);
                if (customBadge) customBadge.hidden = level !== -1;
            }
        });

        permCheckboxes.forEach((cb) => {
            const id = Number(cb.value);
            const tile = document.querySelector(`[data-rbac-perm-row="${id}"]`);
            if (!tile) return;
            tile.classList.toggle('is-on', cb.checked);
            tile.classList.toggle('is-changed', cb.checked !== baselineSet.has(id));
        });

        if (saveBar && unsavedLabel) {
            const diffCount = computeDiff().length;
            saveBar.hidden = diffCount === 0;
            unsavedLabel.textContent = `${diffCount} unsaved ${diffCount === 1 ? 'change' : 'changes'}`;
        }
    };

    // Accordion expand/collapse
    document.querySelectorAll('[data-rbac-expand]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const moduleName = btn.dataset.rbacExpand;
            const willOpen = !expandedModules.has(moduleName);
            if (willOpen) expandedModules.add(moduleName);
            else expandedModules.delete(moduleName);
            setExpanded(moduleName, willOpen);
        });
    });

    // Segmented tier buttons
    document.querySelectorAll('[data-rbac-tier-btn]').forEach((btn) => {
        btn.addEventListener('click', () => {
            if (isLocked) return;
            const [moduleName, levelStr] = btn.dataset.rbacTierBtn.split(':');
            const targetTier = Number(levelStr);
            const cfg = moduleConfigs[moduleName];
            if (!cfg) return;

            cfg.permission_ids.forEach((id) => {
                const cb = getCheckbox(id);
                if (!cb || cb.disabled) return;
                const permTier = permMeta[id]?.tier ?? 3;
                cb.checked = targetTier > 0 && permTier <= targetTier;
            });

            refreshUi();
        });
    });

    // Toggle switches with auto-dependency rules
    permCheckboxes.forEach((cb) => {
        cb.addEventListener('change', () => {
            if (isLocked) return;
            const meta = permMeta[Number(cb.value)];
            if (!meta) return;

            if (cb.checked && meta.requires) {
                const parent = permBySlug[meta.requires];
                const parentCb = parent ? getCheckbox(parent.id) : null;
                if (parentCb && !parentCb.disabled) parentCb.checked = true;
            } else if (!cb.checked) {
                Object.values(permMeta).forEach((child) => {
                    if (child.requires === meta.slug) {
                        const childCb = getCheckbox(child.id);
                        if (childCb && !childCb.disabled) childCb.checked = false;
                    }
                });
            }

            refreshUi();
        });
    });

    document.querySelector('[data-rbac-enable-all]')?.addEventListener('click', () => {
        permCheckboxes.forEach((cb) => { if (!cb.disabled) cb.checked = true; });
        refreshUi();
    });
    document.querySelector('[data-rbac-clear-all]')?.addEventListener('click', () => {
        permCheckboxes.forEach((cb) => { if (!cb.disabled) cb.checked = false; });
        refreshUi();
    });

    nameInput?.addEventListener('input', refreshUi);
    descInput?.addEventListener('input', refreshUi);
    defaultScopeSelect?.addEventListener('change', refreshUi);

    // Search filters tiles and auto-expands matching modules
    searchInput?.addEventListener('input', () => {
        const term = searchInput.value.trim().toLowerCase();
        let visibleModules = 0;

        Object.keys(moduleConfigs).forEach((moduleName) => {
            const modEl = document.querySelector(`[data-rbac-mod="${moduleName}"]`);
            if (!modEl) return;
            const tiles = [...modEl.querySelectorAll('[data-rbac-perm-row]')];
            let matches = 0;

            tiles.forEach((tile) => {
                const hit = !term || (tile.dataset.search || '').includes(term);
                tile.hidden = !hit;
                if (hit) matches++;
            });

            modEl.hidden = matches === 0;
            if (matches > 0) visibleModules++;
            setExpanded(moduleName, term ? matches > 0 : expandedModules.has(moduleName));
        });

        if (emptyState) emptyState.hidden = visibleModules > 0;
    });

    // Discard restores exact saved baseline
    document.querySelector('[data-rbac-discard]')?.addEventListener('click', () => {
        if (nameInput) nameInput.value = baseline.name;
        if (descInput) descInput.value = baseline.description || '';
        if (defaultScopeSelect) defaultScopeSelect.value = baseline.data_scope;

        permCheckboxes.forEach((cb) => { cb.checked = baselineSet.has(Number(cb.value)); });

        refreshUi();
    });

    // Review changes modal
    const reviewCountEl = document.querySelector('[data-rbac-review-count]');
    document.querySelector('[data-rbac-review]')?.addEventListener('click', () => {
        const changes = computeDiff();
        if (!reviewDialog || !reviewList || !changes.length) return;

        if (reviewCountEl) {
            reviewCountEl.textContent = `${changes.length} ${changes.length === 1 ? 'change' : 'changes'}`;
        }

        reviewList.innerHTML = changes.map((c) => {
            const tone = c.type === 'Added' ? 'success' : (c.type === 'Removed' ? 'danger' : 'info');
            return `<div class="rbac-review-row"><span class="ui-badge ui-tone-${tone}">${escapeHtml(c.type)}</span><span>${escapeHtml(c.label)}</span></div>`;
        }).join('');

        reviewDialog.showModal();
    });

    document.querySelectorAll('[data-rbac-review-close]').forEach((btn) => {
        btn.addEventListener('click', () => reviewDialog?.close());
    });
    reviewDialog?.addEventListener('click', (event) => {
        if (event.target === reviewDialog) reviewDialog.close();
    });
    document.querySelector('[data-rbac-confirm-save]')?.addEventListener('click', () => {
        reviewDialog?.close();
        form?.requestSubmit();
    });

    backLink?.addEventListener('click', (event) => {
        if (!isLocked && computeDiff().length > 0 && !confirm('You have unsaved changes. Leave without saving?')) {
            event.preventDefault();
        }
    });

    refreshUi();
})();
</script>
