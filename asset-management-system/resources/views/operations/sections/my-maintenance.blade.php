@php
    $isEmployee = auth()->user()->role?->slug === \App\Models\User::ROLE_EMPLOYEE;
    $reportAction = $isEmployee ? route('employee.maintenance.report') : route('operations.my-maintenance.store');
@endphp

<div class="my-maint-page">
    <x-page-header title="My maintenance requests">
        @if ($reportableAssets->isNotEmpty())
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="report-maintenance">
                    <x-icon name="plus" /> Report problem
                </button>
            </x-slot:actions>
        @endif
    </x-page-header>

    <x-flash-messages />

    <div class="my-maint-head">
        <h2>Maintenance history</h2>
        <span class="my-maint-count">{{ number_format($maintenanceRecords->total()) }}</span>
    </div>

    <x-table caption="My maintenance requests" class="my-maint-table">
        <thead>
            <tr>
                <th>Request</th>
                <th>Asset</th>
                <th>Problem</th>
                <th>Reviewed by</th>
                <th>Submitted</th>
                <th>Status</th>
                <th class="my-maint-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($maintenanceRecords as $record)
                <tr>
                    <td><span class="ui-code">#{{ $record->id }}</span></td>
                    <td>
                        <span class="ui-cell-main">{{ $record->asset?->name ?? '—' }}</span>
                        <span class="ui-cell-sub ui-code">{{ $record->asset?->asset_code }}</span>
                    </td>
                    <td>
                        <span class="ui-cell-main">{{ $record->problemTypeLabel() ?? 'General issue' }}</span>
                        <span class="ui-cell-sub" title="{{ $record->description }}">{{ $record->description }}</span>
                    </td>
                    <td>{{ $record->approvedBy?->name ?? $record->receivedBy?->name ?? 'Pending review' }}</td>
                    <td class="my-maint-date">
                        <span class="ui-cell-main">{{ $record->reported_at?->format('M j, Y') }}</span>
                        <span class="ui-cell-sub">{{ $record->reported_at?->format('H:i') }}</span>
                    </td>
                    <td><x-badge :status="$record->status">{{ $record->statusLabel() }}</x-badge></td>
                    <td class="my-maint-col-actions">
                        <div class="my-maint-actions">
                            <a
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                href="{{ $isEmployee ? route('employee.maintenance.show', $record) : route('operations.maintenance.show', $record) }}"
                                aria-label="View progress"
                            >
                                <x-icon name="eye" />
                            </a>
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="7" title="No maintenance requests yet." icon="maintenance">
                    @if ($reportableAssets->isNotEmpty())
                        <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="report-maintenance">
                            <x-icon name="plus" /> Report problem
                        </button>
                    @endif
                </x-table.empty>
            @endforelse
        </tbody>
        <x-slot:footer>{{ $maintenanceRecords->links() }}</x-slot:footer>
    </x-table>
</div>

@if ($reportableAssets->isNotEmpty())
    <x-dialog-form
        id="report-maintenance"
        class="asset-action-form"
        title="Report an asset problem"
        :action="$reportAction"
        enctype="multipart/form-data"
        submit="Submit request"
    >
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon is-warning" aria-hidden="true"><x-icon name="maintenance" /></span>
            <div class="asset-action-target-meta">
                <span>Maintenance report</span>
                <strong>{{ auth()->user()->name }}</strong>
            </div>
        </div>
        <x-form.field
            scope="report-maintenance"
            name="asset_id"
            label="Asset"
            type="select"
            data-searchable
            required
            placeholder="Select asset"
            :options="$reportableAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' · '.$asset->name])->all()"
        />
        <x-form.field
            scope="report-maintenance"
            name="problem_type"
            label="Problem type"
            type="select"
            :options="$problemTypes ?? \App\Models\MaintenanceProblemType::activeOptions()"
            placeholder="Select type"
        />
        <x-form.field
            scope="report-maintenance"
            name="description"
            label="Problem description"
            type="textarea"
            rows="3"
            required
            minlength="5"
            maxlength="5000"
            placeholder="Describe the issue and when it started"
            :wide="true"
        />
        <x-form.field
            scope="report-maintenance"
            name="photo"
            label="Damage photo (optional)"
            type="file"
            accept="image/jpeg,image/png,image/webp"
            :wide="true"
        />
    </x-dialog-form>
@endif

<style>
    .my-maint-page .ui-page-header { margin-bottom: 16px; }
    .my-maint-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0 0 10px;
    }
    .my-maint-head h2 {
        margin: 0;
        font-size: 1.04rem;
        letter-spacing: -0.02em;
        color: var(--color-ink);
    }
    .my-maint-count {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.74rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .my-maint-table { border-radius: 14px; }
    .my-maint-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .my-maint-table .ui-table th,
    .my-maint-table .ui-table td { padding: 11px 12px; }
    .my-maint-date {
        font-variant-numeric: tabular-nums;
        color: var(--color-muted);
        white-space: nowrap;
    }
    .my-maint-col-actions { text-align: left !important; width: 76px; }
    .my-maint-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
</style>
