<x-page-header :title="$pageTitle">
    <x-slot:actions>
        <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-role">
            <x-icon name="plus" /> Create role
        </button>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

<x-table caption="Roles and permissions" class="admin-list-table">
    <thead>
        <tr>
            <th>Role</th>
            <th>Data scope</th>
            <th class="ui-col-num">Permissions</th>
            <th class="ui-col-num">Employees</th>
            <th>Type</th>
            <th class="role-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($roles as $role)
            <tr>
                <td>
                    <span class="ui-cell-main">{{ $role->name }}</span>
                </td>
                <td>
                    <span class="role-scope-pill">{{ $role->scopeLabel() }}</span>
                </td>
                <td class="ui-col-num">
                    @php($permCount = $role->slug === \App\Models\User::ROLE_ADMIN ? $totalPermissions : $role->permissions_count)
                    <span class="admin-count-pill is-primary">{{ $permCount }} / {{ $totalPermissions }}</span>
                </td>
                <td class="ui-col-num">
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
                            aria-label="Configure permissions for {{ $role->name }}"
                            title="Configure permissions"
                        >
                            <x-icon name="settings" />
                        </a>
                        @if (! $role->is_system)
                            <x-delete-button
                                :action="route('admin.roles.destroy', $role)"
                                confirm="Delete this custom role? Only roles with zero assigned employees can be deleted."
                                icon="disposals"
                                class="ui-icon-btn is-danger"
                                aria-label="Delete {{ $role->name }}"
                            />
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="6" title="No roles configured yet." />
        @endforelse
    </tbody>
</x-table>

<x-dialog-form id="add-role" class="asset-action-form" title="Create custom role" :action="route('admin.roles.store')" submit="Create & configure" size="md">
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
        name="data_scope"
        label="Data scope"
        type="select"
        :options="$scopeOptions"
        value="all"
        required
        :wide="true"
    />
    <x-form.field
        scope="add-role"
        name="copy_from_role_id"
        label="Copy starter permissions from (optional)"
        type="select"
        :options="$roles->pluck('name', 'id')->all()"
        placeholder="Start with empty permissions"
        :wide="true"
    />
    <x-form.field
        scope="add-role"
        name="description"
        label="Description (optional)"
        type="textarea"
        rows="2"
        maxlength="500"
        placeholder="Briefly describe what this role is responsible for"
        :wide="true"
    />
</x-dialog-form>

<style>
    .admin-list-table { border-radius: 14px; }
    .admin-list-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .admin-list-table .ui-table th,
    .admin-list-table .ui-table td { padding: 12px 14px; }
    .role-col-actions { text-align: left !important; width: 104px; }
    .admin-actions { display: flex; align-items: center; gap: 6px; }
    .admin-actions form { display: inline-flex; margin: 0; }
    .role-scope-pill {
        display: inline-flex;
        align-items: center;
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.76rem;
        font-weight: 600;
        white-space: nowrap;
    }
    .admin-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 28px;
        padding: 2px 8px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.78rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .admin-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
    .admin-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
</style>
