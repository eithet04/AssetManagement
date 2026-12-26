<div class="admin-narrow-shell">
    <x-page-header :title="$pageTitle">
        <x-slot:actions>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-job-title"><x-icon name="plus" /> Add job title</button>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <x-table caption="Job titles master" class="admin-list-table admin-job-titles-table">
        <thead>
            <tr>
                <th>Job title</th>
                <th class="admin-col-count">Employees</th>
                <th>Status</th>
                <th class="admin-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($jobTitles as $jobTitle)
                <tr>
                    <td>
                        <div class="ui-asset-cell">
                            <span class="ui-asset-icon"><x-icon name="briefcase" /></span>
                            <span>
                                <span class="ui-cell-main">{{ $jobTitle->name }}</span>
                                @if ($jobTitle->description)
                                    <span class="ui-cell-sub">{{ $jobTitle->description }}</span>
                                @endif
                            </span>
                        </div>
                    </td>
                    <td class="admin-col-count">
                        @if ($jobTitle->employees_count > 0)
                            <span class="admin-count-pill is-primary">{{ number_format($jobTitle->employees_count) }}</span>
                        @else
                            <span class="admin-zero">0</span>
                        @endif
                    </td>
                    <td><x-badge :status="$jobTitle->is_active ? 'active' : 'inactive'" /></td>
                    <td class="admin-col-actions">
                        <div class="admin-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                data-dialog-open="edit-job-title-{{ $jobTitle->id }}"
                                aria-label="Edit"
                                title="Edit"
                            >
                                <x-icon name="edit" />
                            </button>
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="4" title="No job titles yet." icon="briefcase">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="add-job-title"><x-icon name="plus" /> Add job title</button>
                </x-table.empty>
            @endforelse
        </tbody>
    </x-table>
</div>

<x-dialog-form id="add-job-title" class="asset-action-form" title="Add job title" :action="route('admin.job-titles.store')" submit="Add job title" size="sm">
    <x-form.field scope="add-job-title" name="name" label="Job title name" required maxlength="255" placeholder="e.g. Software Engineer" :wide="true" />
    <x-form.field scope="add-job-title" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" maxlength="5000" :wide="true" />
</x-dialog-form>

@foreach ($jobTitles as $jobTitle)
    @php($scope = 'edit-job-title-'.$jobTitle->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit job title" :action="route('admin.job-titles.update', $jobTitle)" method="PUT" size="sm">
        <x-form.field :scope="$scope" name="name" label="Job title name" :value="$jobTitle->name" required maxlength="255" :wide="true" />
        <x-form.field :scope="$scope" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" :value="$jobTitle->description" maxlength="5000" :wide="true" />
        <x-form.field :scope="$scope" name="is_active" label="Status" type="select" :options="$activeOptions" :value="$jobTitle->is_active ? '1' : '0'" :wide="true" />
    </x-dialog-form>
@endforeach

<style>
    .admin-list-table { border-radius: 14px; }
    .admin-list-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .admin-job-titles-table .ui-table { table-layout: fixed; width: 100%; }
    .admin-job-titles-table .ui-table th:nth-child(1) { width: 46%; }
    .admin-job-titles-table .ui-table th:nth-child(2) { width: 18%; }
    .admin-job-titles-table .ui-table th:nth-child(3) { width: 22%; }
    .admin-job-titles-table .ui-table th:nth-child(4) { width: 14%; }
    .admin-col-actions { text-align: left !important; }
    @media (max-width: 640px) {
        .admin-job-titles-table .ui-table { table-layout: auto; }
    }
    .admin-actions { display: flex; align-items: center; justify-content: flex-start; gap: 6px; }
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
    .admin-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
</style>
