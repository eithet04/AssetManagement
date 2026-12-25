<x-page-header :title="$pageTitle">
    <x-slot:actions>
        <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-department"><x-icon name="plus" /> Add department</button>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

<x-table caption="Departments" class="admin-list-table">
    <thead>
        <tr>
            <th>Department</th>
            <th class="ui-col-num">Employees</th>
            <th class="ui-col-num">Assignments</th>
            <th>Status</th>
            <th class="admin-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($departments as $department)
            <tr>
                <td>
                    <div class="ui-asset-cell">
                        <span class="ui-asset-icon"><x-icon name="departments" /></span>
                        <span>
                            <span class="ui-cell-main">{{ $department->name }}</span>
                            @if ($department->description)
                                <span class="ui-cell-sub">{{ $department->description }}</span>
                            @endif
                        </span>
                    </div>
                </td>
                <td class="ui-col-num">
                    @if ($department->employees_count > 0)
                        <span class="admin-count-pill is-primary">{{ number_format($department->employees_count) }}</span>
                    @else
                        <span class="admin-zero">0</span>
                    @endif
                </td>
                <td class="ui-col-num">
                    @if ($department->asset_assignments_count > 0)
                        <span class="admin-count-pill is-success">{{ number_format($department->asset_assignments_count) }}</span>
                    @else
                        <span class="admin-zero">0</span>
                    @endif
                </td>
                <td><x-badge :status="$department->is_active ? 'active' : 'inactive'" /></td>
                <td class="admin-col-actions">
                    <div class="admin-actions">
                        <button
                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                            type="button"
                            data-dialog-open="edit-department-{{ $department->id }}"
                            aria-label="Edit"
                        >
                            <x-icon name="edit" />
                        </button>
                        @php($departmentInUse = ($department->employees_count + $department->locations_count + $department->asset_assignments_count) > 0)
                        <x-delete-button
                            :action="route('admin.departments.destroy', $department)"
                            confirm="Delete this department from active use?"
                            icon="ban"
                            class="ui-icon-btn is-danger"
                            aria-label="Delete"
                            :disabled="$departmentInUse"
                            :tooltip="$departmentInUse ? 'In use — cannot be deleted' : null"
                        />
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="5" title="No departments yet." icon="departments">
                <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="add-department"><x-icon name="plus" /> Add department</button>
            </x-table.empty>
        @endforelse
    </tbody>
</x-table>

<x-dialog-form id="add-department" class="asset-action-form" title="Add department" :action="route('admin.departments.store')" submit="Add department" size="sm">
    <x-form.field scope="add-department" name="name" label="Department name" required maxlength="255" placeholder="e.g. Finance" :wide="true" />
    <x-form.field scope="add-department" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" maxlength="5000" :wide="true" />
</x-dialog-form>

@foreach ($departments as $department)
    @php($scope = 'edit-department-'.$department->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit department" :action="route('admin.departments.update', $department)" method="PUT" size="sm">
        <x-form.field :scope="$scope" name="name" label="Department name" :value="$department->name" required maxlength="255" :wide="true" />
        <x-form.field :scope="$scope" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" :value="$department->description" maxlength="5000" :wide="true" />
        <x-form.field :scope="$scope" name="is_active" label="Status" type="select" :options="$activeOptions" :value="$department->is_active ? '1' : '0'" :wide="true" />
    </x-dialog-form>
@endforeach

<style>
    .admin-list-table { border-radius: 14px; }
    .admin-list-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .admin-list-table .ui-table th,
    .admin-list-table .ui-table td { padding: 12px 14px; }
    .admin-col-actions { text-align: left !important; width: 104px; }
    .admin-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
    .admin-actions form { display: inline-flex; margin: 0; }
    .admin-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 28px;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .admin-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
    .admin-count-pill.is-success { background: var(--color-surface-muted); color: var(--color-ink); border: 1px solid var(--color-border); }
    .admin-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
</style>
