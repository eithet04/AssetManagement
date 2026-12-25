@php
    $isTechnician = ! auth()->user()->hasPermission('maintenance.manage') && auth()->user()->hasPermission('maintenance.inspect');
    $canReview = auth()->user()->hasPermission('maintenance.manage');
    $statusOptions = \App\Models\MaintenanceRecord::STATUSES;
    $hasFilters = collect($maintenanceFilters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty();
@endphp

<x-page-header :title="$pageTitle">
    <x-slot:actions>
        @if (! $isTechnician)
            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.my-maintenance') }}"><x-icon name="maintenance" /> My requests</a>
        @endif
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

@if ($canReview)
    @if ($reportedRecords->isNotEmpty())
        <div class="maint-section-head" id="reported">
            <h2>Pending requests</h2>
            <span class="maint-count-pill is-warning">{{ number_format($reportedRecords->total()) }}</span>
        </div>

        <x-table caption="Pending maintenance requests" class="maint-table maint-pending-table">
            <thead>
                <tr>
                    <th>Request</th>
                    <th>Asset</th>
                    <th>Requester</th>
                    <th>Problem</th>
                    <th>Reported</th>
                    <th class="maint-col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($reportedRecords as $record)
                    <tr>
                        <td><a class="ui-link ui-code" href="{{ route('operations.maintenance.show', $record) }}">#{{ $record->id }}</a></td>
                        <td>
                            <div class="ui-asset-cell">
                                <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($record->asset?->category)" /></span>
                                <span>
                                    <span class="ui-cell-main">{{ $record->asset?->name ?? '—' }}</span>
                                    <span class="ui-cell-sub ui-code">{{ collect([$record->asset?->asset_code, $record->asset?->category?->name])->filter()->implode(' · ') }}</span>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="ui-cell-main">{{ $record->createdBy?->name ?? '—' }}</span>
                            <span class="ui-cell-sub">{{ $record->createdBy?->employee?->department?->name ?? '—' }}</span>
                        </td>
                        <td>
                            <span class="maint-problem-text">{{ $record->description }}</span>
                            @if ($record->attachment_path)
                                <a class="ui-link ui-cell-sub" href="{{ route('operations.attachments.download', ['type' => 'maintenance', 'id' => $record->id]) }}">View photo</a>
                            @endif
                        </td>
                        <td class="maint-date">{{ $record->reported_at?->format('M j, Y') ?? '—' }}</td>
                        <td class="maint-col-actions">
                            <div class="maint-actions">
                                <form method="POST" action="{{ route('operations.maintenance.approve', $record) }}" data-confirm="Approve request #{{ $record->id }}?">
                                    @csrf
                                    @method('PUT')
                                    <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-success" type="submit" aria-label="Approve">
                                        <x-icon name="check-circle" />
                                    </button>
                                </form>
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-danger"
                                    type="button"
                                    data-dialog-open="reject-maintenance-{{ $record->id }}"
                                    aria-label="Reject"
                                >
                                    <x-icon name="close" />
                                </button>
                                <x-delete-button
                                    :action="route('operations.records.destroy', ['type' => 'maintenance', 'record' => $record->id])"
                                    label="Delete"
                                    confirm="Delete this unprocessed maintenance request? Only records without workflow history can be deleted; the record will be soft-deleted."
                                    icon="trash"
                                    class="ui-icon-btn is-danger"
                                    aria-label="Delete"
                                />
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
            <x-slot:footer>{{ $reportedRecords->links() }}</x-slot:footer>
        </x-table>
    @else
        <div class="ui-card maint-pending-empty" id="reported">
            <span class="maint-pending-empty-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
            <strong>Pending requests</strong>
            <span class="maint-count-pill">0</span>
            <span class="maint-pending-empty-text">No pending requests</span>
        </div>
    @endif
@endif

<div class="maint-section-head">
    <h2>Maintenance tasks</h2>
    <span class="maint-count-pill">{{ number_format($maintenanceRecords->total()) }}</span>
</div>

<x-table caption="Maintenance requests and tasks" class="maint-table maint-tasks-table">
    <x-slot:toolbar>
        <x-filter-bar :action="route('operations.maintenance')" :active="$hasFilters" :clear="$hasFilters ? route('operations.maintenance') : null" id="maintenance-filters">
            <x-form.field name="q" label="Search" type="search" :value="$maintenanceFilters['q'] ?? ''" placeholder="Request ID, requester or asset" />
            @if ($canReview)
                <x-form.field name="department_id" label="Department" type="select" :options="$maintenanceDepartments" :value="$maintenanceFilters['department_id'] ?? ''" placeholder="All departments" />
                <x-form.field name="category_id" label="Item" type="select" :options="$maintenanceCategories" :value="$maintenanceFilters['category_id'] ?? ''" placeholder="All items" />
            @endif
            <x-form.field name="status" label="Status" type="select" :options="$statusOptions" :value="$maintenanceFilters['status'] ?? ''" placeholder="All statuses" />
        </x-filter-bar>
    </x-slot:toolbar>
    <thead>
        <tr>
            <th>Request</th>
            <th>Asset</th>
            <th>Requester</th>
            <th>Problem</th>
            <th>Status</th>
            <th>Reviewed by</th>
            <th class="maint-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($maintenanceRecords as $record)
            @php
                $requesterDept = $record->createdBy?->employee?->department?->name;
                $requesterRole = $record->createdBy?->role?->slug ? str($record->createdBy->role->slug)->replace('_', ' ')->headline() : null;
            @endphp
            <tr>
                <td>
                    <a class="ui-link ui-cell-main ui-code" href="{{ route('operations.maintenance.show', $record) }}">#{{ $record->id }}</a>
                    <span class="ui-cell-sub maint-date">{{ $record->reported_at?->format('M j, Y') ?? '—' }}</span>
                </td>
                <td>
                    <div class="ui-asset-cell">
                        <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($record->asset?->category)" /></span>
                        <span>
                            <span class="ui-cell-main">{{ $record->asset?->name ?? '—' }}</span>
                            <span class="ui-cell-sub ui-code">{{ collect([$record->asset?->asset_code, $record->asset?->category?->name])->filter()->implode(' · ') }}</span>
                        </span>
                    </div>
                </td>
                <td>
                    <span class="ui-cell-main">{{ $record->createdBy?->name ?? '—' }}</span>
                    @if ($requesterDept || $requesterRole)
                        <span class="ui-cell-sub">{{ collect([$requesterDept, $requesterRole])->filter()->implode(' · ') }}</span>
                    @endif
                </td>
                <td><span class="maint-problem-text">{{ $record->description }}</span></td>
                <td>
                    <x-badge :status="$record->status">{{ $record->statusLabel() }}</x-badge>
                    <span class="ui-cell-sub">Asset: {{ \Illuminate\Support\Str::headline($record->asset?->status ?? 'unknown') }}</span>
                </td>
                <td>
                    <span class="ui-cell-main">{{ $record->approvedBy?->name ?? $record->receivedBy?->name ?? '—' }}</span>
                    @if ($record->completed_at)
                        <span class="ui-cell-sub">Completed {{ $record->completed_at->format('M j, Y') }}</span>
                    @elseif ($record->approved_at)
                        <span class="ui-cell-sub">Approved {{ $record->approved_at->format('M j, Y') }}</span>
                    @endif
                </td>
                <td class="maint-col-actions">
                    <div class="maint-actions">
                        <a
                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                            href="{{ route('operations.maintenance.show', $record) }}"
                            aria-label="View details"
                        >
                            <x-icon name="eye" />
                        </a>
                        @if ($canReview && in_array($record->status, ['approved', 'requested', 'in_progress', 'awaiting_receipt'], true))
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-success"
                                type="button"
                                data-dialog-open="complete-maintenance-{{ $record->id }}"
                                aria-label="Complete & restore status"
                            >
                                <x-icon name="check-circle" />
                            </button>
                        @endif
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="7" title="No maintenance tasks found." icon="maintenance" />
        @endforelse
    </tbody>
    <x-slot:footer>{{ $maintenanceRecords->links() }}</x-slot:footer>
</x-table>

@foreach ($reportedRecords as $record)
    <x-dialog-form :id="'reject-maintenance-'.$record->id" class="asset-action-form" title="Reject request" :action="route('operations.maintenance.reject', $record)" method="PUT" submit="Reject request" size="sm">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
            <div class="asset-action-target-meta">
                <span>Request #{{ $record->id }}</span>
                <strong>{{ $record->asset?->asset_code }} · {{ $record->asset?->name }}</strong>
            </div>
        </div>
        <x-form.field name="rejection_reason" label="Reason for rejection" type="textarea" rows="3" placeholder="Explain why this request is rejected" required minlength="3" maxlength="2000" :wide="true" />
    </x-dialog-form>
@endforeach

@foreach ($maintenanceRecords->whereIn('status', ['approved', 'requested', 'in_progress', 'awaiting_receipt']) as $record)
    @php
        $hasHolder = $record->asset?->current_employee_id !== null;
        $statusChoices = $hasHolder
            ? ['available' => 'Available (return to stock)', 'assigned' => 'Assigned (keep with current holder)']
            : ['available' => 'Available (ready for assignment)'];
    @endphp
    <x-dialog-form :id="'complete-maintenance-'.$record->id" class="asset-action-form" title="Complete maintenance & update status" :action="route('operations.maintenance.complete', $record)" method="PUT" submit="Save & complete">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
            <div class="asset-action-target-meta">
                <span>Request #{{ $record->id }}</span>
                <strong>{{ $record->asset?->asset_code }} · {{ $record->asset?->name }}</strong>
            </div>
        </div>
        <div class="ui-field ui-field-full">
            <span class="ui-label">Reported problem</span>
            <p class="ui-readonly">{{ $record->description }}</p>
        </div>
        <x-form.field name="final_condition" label="Restored condition" type="select" required :options="['good' => 'Good (reusable)', 'fair' => 'Fair (reusable)', 'damaged' => 'Damaged (cannot be repaired)']" value="good" />
        <x-form.field name="asset_status" label="Asset status" type="select" required :options="$statusChoices" :value="$hasHolder ? 'assigned' : 'available'" />
        <x-form.field name="cost" label="Repair cost (optional)" type="number" min="0" step="0.01" placeholder="0.00" :value="$record->cost" />
        <x-form.field name="repair_description" label="Repair notes (optional)" type="textarea" rows="2" placeholder="Describe work completed" maxlength="5000" :wide="true" />
        <x-form.field name="handover_remarks" label="Remarks (optional)" type="textarea" rows="2" placeholder="Optional remarks" maxlength="2000" :wide="true" />
    </x-dialog-form>
@endforeach

<style>
    .maint-section-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 16px 0 10px;
    }
    .maint-section-head:first-of-type { margin-top: 4px; }
    .ui-card.maint-pending-empty {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 11px 16px;
        margin-bottom: 16px;
        border-radius: 12px;
    }
    .maint-pending-empty-icon {
        display: grid;
        place-items: center;
        width: 26px;
        height: 26px;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-icon-strong);
        flex: none;
    }
    .maint-pending-empty-icon .icon { width: 15px; height: 15px; }
    .maint-pending-empty strong {
        color: var(--color-ink);
        font-size: 0.9rem;
        font-weight: 650;
    }
    .maint-pending-empty-text {
        margin-left: auto;
        color: var(--color-muted);
        font-size: 0.82rem;
    }
    .maint-section-head h2 {
        margin: 0;
        font-size: 1.08rem;
        letter-spacing: -0.02em;
        color: var(--color-ink);
    }
    .maint-count-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.75rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .maint-count-pill.is-warning {
        background: var(--color-surface-muted);
        color: var(--color-ink);
        border: 1px solid var(--color-border-strong);
    }
    .maint-table {
        border-radius: 14px;
        margin-bottom: 18px;
    }
    html[data-look='enterprise'] #maintenance-filters.ui-filters {
        display: flex;
        flex-wrap: nowrap;
        align-items: flex-end;
        gap: 10px;
        width: 100%;
    }
    html[data-look='enterprise'] #maintenance-filters > .ui-field {
        flex: 1 1 0;
        min-width: 0;
        max-width: none;
        margin: 0;
    }
    html[data-look='enterprise'] #maintenance-filters > .ui-field:first-child {
        flex: 1.7 1 0;
        max-width: none;
    }
    html[data-look='enterprise'] #maintenance-filters > .ui-filters-actions {
        flex: none;
        margin-left: 0;
    }
    .maint-table .ui-table {
        table-layout: fixed;
        width: 100%;
    }
    .maint-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
        white-space: nowrap;
    }
    .maint-table .ui-table th,
    .maint-table .ui-table td {
        padding: 12px 12px;
        vertical-align: middle;
    }
    .maint-table .ui-table td {
        overflow-wrap: break-word;
    }
    .maint-table .ui-asset-cell {
        min-width: 0;
    }
    .maint-table .ui-asset-cell > span:last-child {
        min-width: 0;
    }
    .maint-table .ui-badge {
        max-width: 100%;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    /* Pending requests table: 6 columns */
    .maint-pending-table .ui-table th:nth-child(1) { width: 78px; }
    .maint-pending-table .ui-table th:nth-child(2) { width: 25%; }
    .maint-pending-table .ui-table th:nth-child(3) { width: 15%; }
    .maint-pending-table .ui-table th:nth-child(4) { width: auto; }
    .maint-pending-table .ui-table th:nth-child(5) { width: 118px; }
    .maint-pending-table .ui-table th:nth-child(6) { width: 124px; }

    /* Maintenance tasks table: 7 columns with explicit widths to prevent overlap */
    .maint-tasks-table .ui-table th:nth-child(1) { width: 108px; }
    .maint-tasks-table .ui-table th:nth-child(2) { width: 22%; }
    .maint-tasks-table .ui-table th:nth-child(3) { width: 13%; }
    .maint-tasks-table .ui-table th:nth-child(4) { width: auto; }
    .maint-tasks-table .ui-table th:nth-child(5) { width: 180px; }
    .maint-tasks-table .ui-table th:nth-child(6) { width: 158px; }
    .maint-tasks-table .ui-table th:nth-child(7) { width: 92px; }

    .maint-problem-text {
        display: block;
        color: var(--color-ink);
        font-size: 0.85rem;
        line-height: 1.4;
        white-space: normal;
        overflow-wrap: break-word;
    }
    .maint-date {
        white-space: nowrap;
        font-variant-numeric: tabular-nums;
        color: var(--color-muted);
        font-size: 0.8rem;
    }
    .maint-col-actions {
        text-align: right !important;
        white-space: nowrap;
    }
    .maint-actions {
        display: inline-flex;
        align-items: center;
        justify-content: flex-end;
        gap: 6px;
        white-space: nowrap;
    }
    .maint-actions form { display: inline-flex; margin: 0; }

    @media (max-width: 1120px) {
        html[data-look='enterprise'] #maintenance-filters.ui-filters {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
        }
        .maint-table .ui-table {
            table-layout: auto;
        }
    }
    @media (max-width: 640px) {
        html[data-look='enterprise'] #maintenance-filters.ui-filters {
            grid-template-columns: 1fr;
        }
    }
</style>
