<x-page-header :title="$pageTitle">
    <x-slot:actions>
        <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="add-role">
            <x-icon name="plus" /> Create role
        </button>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

<div class="rbac-tabs" role="tablist" aria-label="Roles view">
    <button class="rbac-tab is-active" type="button" role="tab" aria-selected="true" data-roles-tab="list">
        Roles
    </button>
    <button class="rbac-tab" type="button" role="tab" aria-selected="false" data-roles-tab="compare">
        Compare roles
    </button>
</div>

<section data-roles-panel="list" role="tabpanel">
    <x-table caption="Roles and permissions" class="rbac-list-table">
        <thead>
            <tr>
                <th>Role</th>
                <th>Default scope</th>
                <th class="admin-col-count">Employees</th>
                <th>Type</th>
                <th class="role-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($roles as $role)
                @php
                    $overrideCount = $role->moduleScopeOverrideCount();
                @endphp
                <tr>
                    <td>
                        <a class="rbac-role-link" href="{{ route('admin.roles.edit', $role) }}">{{ $role->name }}</a>
                    </td>
                    <td>
                        <div class="rbac-scope-cell">
                            <span class="role-scope-pill">{{ $role->scopeLabel() }}</span>
                            @if ($overrideCount > 0)
                                <span class="rbac-override-note">
                                    {{ $overrideCount }} {{ \Illuminate\Support\Str::plural('module', $overrideCount) }} {{ $overrideCount === 1 ? 'differs' : 'differ' }}
                                </span>
                            @endif
                        </div>
                    </td>
                    <td class="admin-col-count">
                        @if ($role->users_count > 0)
                            <span class="admin-count-pill">{{ number_format($role->users_count) }}</span>
                        @else
                            <span class="admin-zero">0</span>
                        @endif
                    </td>
                    <td>
                        <x-badge :tone="$role->is_system ? 'info' : 'success'">
                            {{ $role->is_system ? 'Built-in' : 'Custom' }}
                        </x-badge>
                    </td>
                    <td class="role-col-actions">
                        <div class="admin-actions">
                            <a
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                href="{{ route('admin.roles.edit', $role) }}"
                                aria-label="{{ $role->slug === \App\Models\User::ROLE_ADMIN ? 'View' : 'Edit' }} {{ $role->name }}"
                                title="{{ $role->slug === \App\Models\User::ROLE_ADMIN ? 'View permissions' : 'Edit permissions' }}"
                            >
                                <x-icon :name="$role->slug === \App\Models\User::ROLE_ADMIN ? 'eye' : 'edit'" />
                            </a>
                            @if (! $role->is_system)
                                @php
                                    $roleInUse = ($role->users_count ?? 0) > 0;
                                @endphp
                                <x-delete-button
                                    :action="route('admin.roles.destroy', $role)"
                                    confirm="Delete this custom role? Only roles with zero assigned employees can be deleted."
                                    icon="trash"
                                    class="ui-icon-btn is-danger"
                                    aria-label="Delete {{ $role->name }}"
                                    :disabled="$roleInUse"
                                    :tooltip="$roleInUse ? 'In use — reassign employees before deleting' : null"
                                />
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="5" title="No roles configured yet." />
            @endforelse
        </tbody>
    </x-table>
</section>

<section data-roles-panel="compare" role="tabpanel" hidden>
    <div class="ui-card rbac-compare-card">
        <div class="rbac-compare-scroll">
            <table class="rbac-compare-table">
                <thead>
                    <tr>
                        <th class="rbac-compare-role-col">Role</th>
                        @foreach ($moduleMeta as $moduleName => $meta)
                            <th class="rbac-compare-mod-col" title="{{ $meta['description'] }}">
                                {{ $moduleName }}
                            </th>
                        @endforeach
                    </tr>
                </thead>
                <tbody>
                    @foreach ($roles as $role)
                        <tr>
                            <td class="rbac-compare-role-col">
                                <a class="rbac-compare-role-link" href="{{ route('admin.roles.edit', $role) }}">{{ $role->name }}</a>
                                <div class="rbac-compare-role-scope">{{ $scopeOptions[$role->effectiveDataScope()] ?? $role->scopeLabel() }}</div>
                            </td>
                            @foreach ($moduleMeta as $moduleName => $meta)
                                @php
                                    $level = $compareLevels[$role->id][$moduleName] ?? 0;
                                    $badgeTone = match ($level) {
                                        3 => 'success',
                                        2 => 'primary',
                                        1 => 'info',
                                        -1 => 'warning',
                                        default => null,
                                    };
                                    $badgeLabel = $level === -1 ? 'Custom' : ($tierLabels[$level] ?? 'None');
                                @endphp
                                <td class="rbac-compare-cell">
                                    @if ($level === 0)
                                        <span class="rbac-compare-none">—</span>
                                    @else
                                        <x-badge :tone="$badgeTone">{{ $badgeLabel }}</x-badge>
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>

<x-dialog-form id="add-role" class="asset-action-form" title="Create role" :action="route('admin.roles.store')" submit="Create & configure" size="md">
    <x-form.field
        scope="add-role"
        name="name"
        label="Role name"
        required
        maxlength="120"
        placeholder="e.g. Storekeeper, Branch Manager, Biomedical Engineer"
        :wide="true"
    />
    <x-form.field
        scope="add-role"
        name="copy_from_role_id"
        label="Start from"
        type="select"
        :options="$roles->pluck('name', 'id')->all()"
        placeholder="Empty role"
        :wide="true"
    />
    <x-form.field
        scope="add-role"
        name="data_scope"
        label="Default scope"
        type="select"
        :options="$scopeOptions"
        value="own"
        required
        :wide="true"
    />
    <x-form.field
        scope="add-role"
        name="description"
        label="Description (optional)"
        type="textarea"
        rows="2"
        maxlength="300"
        placeholder="Briefly describe what this role is responsible for"
        :wide="true"
    />
</x-dialog-form>

<style>
    .rbac-tabs {
        display: flex;
        align-items: center;
        gap: 18px;
        border-bottom: 1px solid var(--color-border);
        margin: 0 0 10px;
    }
    .rbac-tab {
        border: 0;
        border-bottom: 2px solid transparent;
        background: transparent;
        color: var(--color-muted);
        font: inherit;
        font-size: 0.86rem;
        font-weight: 600;
        padding: 7px 0;
        margin-bottom: -1px;
        cursor: pointer;
        transition: color 0.14s ease, border-color 0.14s ease;
    }
    .rbac-tab:hover { color: var(--color-ink); }
    .rbac-tab.is-active {
        color: var(--color-primary);
        border-bottom-color: var(--color-primary);
    }

    .rbac-list-table { width: 100%; max-width: 940px; border-radius: 12px; }
    .rbac-list-table .ui-table { width: 100%; table-layout: fixed; }
    .rbac-list-table .ui-table th:nth-child(1) { width: 34%; }
    .rbac-list-table .ui-table th:nth-child(2) { width: 24%; }
    .rbac-list-table .ui-table th:nth-child(3) { width: 14%; }
    .rbac-list-table .ui-table th:nth-child(4) { width: 16%; }
    .rbac-list-table .ui-table th:nth-child(5) { width: 12%; }
    .rbac-list-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.68rem;
        letter-spacing: 0.05em;
        padding: 8px 12px;
    }
    .rbac-list-table .ui-table td {
        padding: 8px 12px;
        vertical-align: middle;
    }

    .rbac-role-link {
        color: var(--color-ink);
        font-size: 0.88rem;
        font-weight: 650;
        text-decoration: none;
        width: fit-content;
    }
    .rbac-role-link:hover {
        color: var(--color-primary);
        text-decoration: underline;
    }
    .rbac-scope-cell { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; }
    .rbac-override-note { font-size: 0.69rem; color: var(--color-primary-ink); font-weight: 600; }

    .role-col-actions { text-align: left !important; }
    .admin-actions { display: flex; align-items: center; gap: 4px; }
    .admin-actions form { display: inline-flex; margin: 0; }
    .role-scope-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.74rem;
        font-weight: 600;
        white-space: nowrap;
    }
    .admin-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 24px;
        padding: 1px 7px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.75rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .admin-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; font-size: 0.78rem; }

    /* Compact zero-scroll compare matrix */
    .rbac-compare-card {
        padding: 0;
        border-radius: 12px;
        overflow: hidden;
    }
    .rbac-compare-scroll { overflow-x: auto; }
    .rbac-compare-table {
        width: 100%;
        table-layout: fixed;
        border-collapse: collapse;
    }
    .rbac-compare-table th,
    .rbac-compare-table td {
        padding: 8px 6px;
        border-bottom: 1px solid var(--color-border);
        vertical-align: middle;
    }
    .rbac-compare-table thead th {
        background: var(--color-surface-muted);
        font-size: 0.72rem;
        font-weight: 700;
        color: var(--color-ink);
        vertical-align: middle;
        padding-top: 10px;
        padding-bottom: 10px;
    }
    .rbac-compare-table tbody tr:last-child td { border-bottom: 0; }
    .rbac-compare-role-col {
        width: 185px;
        text-align: left;
        padding-left: 14px !important;
        padding-right: 10px !important;
        border-right: 1px solid var(--color-border);
    }
    .rbac-compare-mod-col,
    .rbac-compare-cell {
        text-align: center;
    }
    .rbac-compare-mod-col {
        line-height: 1.25;
        word-break: break-word;
    }
    .rbac-compare-role-link {
        color: var(--color-ink);
        text-decoration: none;
        font-weight: 650;
        font-size: 0.83rem;
        line-height: 1.25;
    }
    .rbac-compare-role-link:hover {
        color: var(--color-primary);
        text-decoration: underline;
    }
    .rbac-compare-role-scope {
        margin-top: 2px;
        font-size: 0.69rem;
        font-weight: 500;
        color: var(--color-muted);
    }
    .rbac-compare-cell .ui-badge {
        font-size: 0.68rem;
        padding: 2px 7px;
    }
    .rbac-compare-none {
        font-size: 0.78rem;
        color: var(--color-subtle);
    }

    @media (max-width: 760px) {
        .rbac-compare-table { table-layout: auto; min-width: 680px; }
        .rbac-list-table .ui-table { table-layout: auto; }
    }
</style>

@php
    $roleScopesMap = $roles->mapWithKeys(fn ($r) => [(string) $r->id => $r->effectiveDataScope()])->all();
@endphp

<script>
(() => {
    const tabs = [...document.querySelectorAll('[data-roles-tab]')];
    const panels = [...document.querySelectorAll('[data-roles-panel]')];

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            const target = tab.dataset.rolesTab;
            tabs.forEach((t) => {
                const active = t.dataset.rolesTab === target;
                t.classList.toggle('is-active', active);
                t.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach((panel) => {
                panel.hidden = panel.dataset.rolesPanel !== target;
            });
        });
    });

    const roleScopes = @json($roleScopesMap);
    const startFromSelect = document.getElementById('add-role-copy_from_role_id');
    const defaultScopeSelect = document.getElementById('add-role-data_scope');

    startFromSelect?.addEventListener('change', () => {
        if (!defaultScopeSelect) return;
        const selectedId = startFromSelect.value;
        defaultScopeSelect.value = selectedId && roleScopes[selectedId] ? roleScopes[selectedId] : 'own';
    });
})();
</script>
