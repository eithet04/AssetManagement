@php
    // Phase 11: one page for assignments, returns, transfers and asset requests. Tabs follow the role.
    $operationTabs = $showCurrentAssignments ? ['current-assignments' => 'Currently assigned'] : [];
    $operationTabs['assignment-history'] = 'Assignment history';
    if ($canRecordReturns) {
        $operationTabs['returns'] = 'Record a return';
    }
    $operationTabs['return-history'] = 'Return history';
    $operationCounts = ['returns' => $openAssignments->count()];
    if ($showTransfers) {
        $operationTabs['transfers'] = 'Transfers';
    }
    if ($showRequests) {
        $operationTabs['requests'] = 'Asset requests';
        $operationCounts['requests'] = $requests->getCollection()->where('status', 'pending')->count() ?: null;
    }
@endphp

<x-page-header :title="$pageTitle">
    @if (($showTransfers && $canTransferAssets) || $canAssignAssets)
        <x-slot:actions>
            @if ($showTransfers && $canTransferAssets)
                <button class="ui-btn ui-btn-secondary" type="button" data-dialog-open="transfer-asset"><x-icon name="transfers" /> Transfer asset</button>
            @endif
            @if ($canAssignAssets)
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="assign-asset"><x-icon name="plus" /> Assign asset</button>
            @endif
        </x-slot:actions>
    @endif
</x-page-header>

<x-flash-messages />

<x-tabs label="Asset operations" :tabs="$operationTabs" :counts="array_filter($operationCounts, fn ($count) => $count !== null)" />

@if ($showCurrentAssignments)
<div class="ops-tab-panel" id="current-assignments" data-tab-panel role="tabpanel" aria-labelledby="tab-current-assignments">
    <x-table caption="Currently assigned items" class="ops-table">
        <x-slot:toolbar>
            <form class="ui-filters ops-filters" method="GET" action="{{ route('operations.assignments') }}#current-assignments" data-filters>
                <x-form.field name="holder_type" label="Assigned to" type="select" :options="['employee' => 'Employee', 'location' => 'Location']" placeholder="All" :value="$currentAssignmentFilters['holder_type'] ?? ''" />
                <div class="ops-filter-bar-actions">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="submit">Filter</button>
                    @if (! empty($currentAssignmentFilters['holder_type']))
                        <a class="ui-btn ui-btn-ghost ui-btn-sm" href="{{ route('operations.assignments') }}#current-assignments">Clear</a>
                    @endif
                </div>
                <span class="ops-filter-count">{{ number_format($currentAssignments->total()) }} {{ \Illuminate\Support\Str::plural('item', $currentAssignments->total()) }}</span>
            </form>
        </x-slot:toolbar>
        <thead><tr><th>Asset</th><th>Assigned to</th><th>Location</th><th>Assigned</th><th>Assigned by</th></tr></thead>
        <tbody>
            @forelse ($currentAssignments as $assignment)
                <tr>
                    <td><x-asset-cell :asset="$assignment->asset" /></td>
                    <td><span class="ui-cell-main">{{ $assignment->holderLabel() }}</span><span class="ui-cell-sub">{{ ucfirst($assignment->assignment_type ?? 'employee') }}</span></td>
                    <td>{{ $assignment->assignment_type === 'location' ? ($assignment->location?->name ?? '—') : ($assignment->employee?->location?->name ?? '—') }}</td>
                    <td class="ops-date">{{ $assignment->assigned_at?->format('M j, Y') }}</td>
                    <td>{{ $assignment->assignedBy?->name ?? 'System' }}</td>
                </tr>
            @empty
                <x-table.empty colspan="5" title="No items are currently assigned." />
            @endforelse
        </tbody>
        <x-slot:footer>{{ $currentAssignments->links() }}</x-slot:footer>
    </x-table>
</div>
@endif

<div class="ops-tab-panel" id="assignment-history" data-tab-panel role="tabpanel" aria-labelledby="tab-assignment-history">
    @php
        $assetOptions = $assignmentAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' - '.$asset->name])->all();
        $locationOptions = $assignmentLocations->pluck('name', 'id')->all();
        $itemOptions = $assignmentCategories->pluck('name', 'id')->all();
        $historyStatuses = ['active' => 'Active', 'returned' => 'Returned', 'transferred' => 'Transferred out', 'closed' => 'Closed'];
        $hasAssignmentFilters = collect($assignmentFilters ?? [])->filter(fn ($v) => filled($v))->isNotEmpty();
    @endphp
    <x-table caption="Assignment history" class="ops-table">
        <x-slot:toolbar>
            <form class="ui-filters ops-filters" method="GET" action="{{ route('operations.assignments') }}#assignment-history" data-filters>
                <div class="ops-filter-grid">
                    <x-form.field name="asset_id" label="Asset" type="select" :options="$assetOptions" placeholder="All assets" :value="$assignmentFilters['asset_id'] ?? ''" />
                    <x-form.field name="location_id" label="Location" type="select" :options="$locationOptions" placeholder="All locations" :value="$assignmentFilters['location_id'] ?? ''" />
                    <x-form.field name="category_id" label="Item" type="select" :options="$itemOptions" placeholder="All items" :value="$assignmentFilters['category_id'] ?? ''" />
                    <x-form.field name="status" label="Status" type="select" :options="$historyStatuses" placeholder="All statuses" :value="$assignmentFilters['status'] ?? ''" />
                </div>
                <div class="ops-filter-bar-actions">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="submit">Filter</button>
                    @if ($hasAssignmentFilters)
                        <a class="ui-btn ui-btn-ghost ui-btn-sm" href="{{ route('operations.assignments') }}#assignment-history">Clear</a>
                    @endif
                </div>
                <span class="ops-filter-count">{{ number_format($assignments->total()) }} {{ \Illuminate\Support\Str::plural('assignment', $assignments->total()) }}</span>
            </form>
        </x-slot:toolbar>
        <thead><tr><th>Asset</th><th>Assigned to</th><th>Assigned</th><th>Assignment state</th>@if ($canAssignAssets)<th class="ops-col-actions">Actions</th>@endif</tr></thead>
        <tbody>
            @forelse ($assignments as $assignment)
                <tr>
                    <td><x-asset-cell :asset="$assignment->asset" /></td>
                    <td><span class="ui-cell-main">{{ $assignment->assignment_type === 'location' ? $assignment->location?->name : $formatName($assignment->employee) }}</span><span class="ui-cell-sub">{{ $assignment->source_action === 'TRANSFER' ? 'Transfer' : 'Initial' }} · {{ ucfirst($assignment->assignment_type ?? 'employee') }}</span></td>
                    <td class="ops-date"><span class="ui-cell-main">{{ $assignment->assigned_at?->format('M j, Y') }}</span><span class="ui-cell-sub">by {{ $assignment->assignedBy?->name ?? '—' }}</span></td>
                    <td>
                        <div class="ops-state-stack">
                            <div class="ops-state-top">
                                @if ($next = $assignment->nextAssignments->first())
                                    <x-badge tone="info">Transferred out</x-badge>
                                    <span class="ops-state-meta">To {{ $next->employee ? $formatName($next->employee) : $next->location?->name }} · {{ $assignment->closed_at?->format('M j, Y') }}</span>
                                @elseif ($assignment->closed_at)
                                    <x-badge tone="neutral">{{ $assignment->assetReturn ? 'Returned' : 'Closed' }}</x-badge>
                                    <span class="ops-state-meta">{{ $assignment->closed_at->format('M j, Y') }}</span>
                                @else
                                    <x-badge tone="primary">Active</x-badge>
                                @endif
                            </div>
                            @if ($assignment->source_action === 'TRANSFER')
                                <div class="ops-state-note">
                                    <span>From {{ $assignment->previousAssignment?->employee ? $formatName($assignment->previousAssignment->employee) : ($assignment->previousAssignment?->location?->name ?? 'Unassigned') }}</span>
                                    @if (filled($assignment->transfer_reason))
                                        <span>· {{ $assignment->transfer_reason }}</span>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </td>
                    @if ($canAssignAssets)
                        <td class="ops-col-actions">
                            <div class="ops-actions">
                                @if ($assignment->source_action !== 'TRANSFER' && $assignment->nextAssignments->isEmpty() && $assignment->closed_at === null)
                                    <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn" type="button" data-dialog-open="edit-assignment-{{ $assignment->id }}" aria-label="Edit">
                                        <x-icon name="edit" />
                                    </button>
                                    <x-delete-button
                                        :action="route('operations.records.destroy', ['type' => 'assignment', 'record' => $assignment->id])"
                                        label="Undo"
                                        title="Undo this assignment?"
                                        confirm="Use this only to correct a mistake. If there are no dependent transactions, the assignment is soft-deleted, the asset goes back to Available, and the change is kept in history."
                                        icon="returns"
                                        class="ui-icon-btn is-danger"
                                        aria-label="Undo"
                                    />
                                @else
                                    <span class="ui-muted">—</span>
                                @endif
                            </div>
                        </td>
                    @endif
                </tr>
            @empty
                <x-table.empty :colspan="$canAssignAssets ? 5 : 4" title="No assignments recorded yet." />
            @endforelse
        </tbody>
        <x-slot:footer>{{ $assignments->links() }}</x-slot:footer>
    </x-table>
</div>

@include('operations.sections.returns', ['embedded' => true])
@if ($showTransfers)
    @include('operations.sections.transfers')
@endif
@if ($showRequests)
    @include('operations.sections.requests')
@endif

@if ($canAssignAssets)
@php
    $assignItemOptions = $assignmentCategories->pluck('name', 'id')->all();
    $oldAssignItemId = old('_dialog') === 'assign-asset' ? (string) old('assign_category_id', '') : '';
    $initialSelectedAssets = ($oldSelectedAssets ?? collect())->map(fn ($asset) => [
        'id' => (string) $asset->id,
        'asset_code' => $asset->asset_code,
        'name' => $asset->name,
    ])->values()->all();
@endphp
<x-dialog-form id="assign-asset" class="asset-action-form assign-bulk-form" title="Assign assets" :action="route('operations.assignments.store')" submit="Assign assets" size="lg">
    <x-form.field scope="assign-asset" name="assignment_type" label="Assign to" type="select" :options="['employee' => 'Employee', 'location' => 'Location']" required />

    <div class="assign-target-slot" data-assignment-target="employee">
        <x-form.field scope="assign-asset" name="employee_id" label="Employee" type="select" data-searchable
            :options="$employees->mapWithKeys(fn ($employee) => [$employee->id => $formatName($employee)])->all()" placeholder="Select employee" />
    </div>
    <div class="assign-target-slot" data-assignment-target="location" hidden>
        <x-form.field scope="assign-asset" name="location_id" label="Location" type="select" data-searchable
            :options="$locations->mapWithKeys(fn ($location) => [$location->id => $location->name])->all()" placeholder="Select location" />
    </div>

    <x-form.field scope="assign-asset" name="assign_category_id" label="Item" type="select" data-searchable data-asset-item-filter
        :options="$assignItemOptions" :value="$oldAssignItemId" placeholder="Select item first" :wide="true" />

    <fieldset
        class="ui-field ui-field-full assign-picker-field"
        data-available-assets-url="{{ route('operations.assignments.available-assets') }}"
        data-initial-selected='@json($initialSelectedAssets)'
    >
        <div class="assign-picker-head">
            <legend class="ui-label">Assets <span class="ui-required" aria-hidden="true">*</span></legend>
            <span class="assign-picker-count" data-asset-selected-count aria-live="polite">0 assets selected</span>
        </div>
        <div class="assign-picker-box">
            <div class="assign-picker-search">
                <x-icon name="search" />
                <input type="search" data-asset-search aria-label="Search available assets" placeholder="Select an item first, then search by code or name..." autocomplete="off" disabled>
            </div>
            <div class="assign-picker-list" role="group" aria-label="Available assets" data-asset-results-list>
                <span class="assign-picker-empty" data-asset-status-message>Select an item above to load available assets.</span>
            </div>
            <div class="assign-picker-pager" data-asset-pager hidden>
                <span class="assign-pager-summary" data-asset-pager-summary></span>
                <div class="assign-pager-controls">
                    <button type="button" class="ui-btn ui-btn-ghost ui-btn-sm" data-asset-prev disabled>‹ Prev</button>
                    <span class="assign-pager-page" data-asset-pager-page>1 / 1</span>
                    <button type="button" class="ui-btn ui-btn-ghost ui-btn-sm" data-asset-next disabled>Next ›</button>
                </div>
            </div>
        </div>
        <div data-selected-asset-inputs></div>
        <div class="assign-selected-bar" data-asset-selected-list hidden>
            <ul class="assign-selected-chips"></ul>
        </div>
        @if (old('_dialog') === 'assign-asset' && $errors->has('asset_ids'))
            <p class="ui-error">{{ $errors->first('asset_ids') }}</p>
        @endif
    </fieldset>

    <x-form.field scope="assign-asset" name="assigned_at" label="Assignment date" type="date" :value="now()->toDateString()" required :wide="true" />
    <x-form.field scope="assign-asset" name="remarks" label="Remarks" type="textarea" rows="2" placeholder="Optional note" maxlength="5000" :wide="true" />
</x-dialog-form>



@foreach ($assignments as $assignment)
    @if ($assignment->source_action !== 'TRANSFER' && $assignment->nextAssignments->isEmpty() && $assignment->closed_at === null)
        @php($scope = 'edit-assignment-'.$assignment->id)
        <x-dialog-form :id="$scope" class="asset-action-form" title="Edit assignment" :action="route('operations.records.update', ['type' => 'assignment', 'record' => $assignment->id])" method="PUT" size="sm">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="assignments" /></span>
                <div class="asset-action-target-meta">
                    <span>Assignment</span>
                    <strong>{{ $assignment->asset?->asset_code }} · {{ $assignment->assignment_type === 'location' ? $assignment->location?->name : $formatName($assignment->employee) }}</strong>
                </div>
            </div>
            <x-form.field :scope="$scope" name="assigned_at" label="Assigned date" type="date" :value="$assignment->assigned_at?->format('Y-m-d')" required :wide="true" />
            <x-form.field :scope="$scope" name="remarks" label="Remarks" :value="$assignment->remarks" placeholder="Optional remarks" maxlength="5000" :wide="true" />
        </x-dialog-form>
    @endif
@endforeach
@endif

@include('operations.partials.assignment-target-script')

<style>
    .ops-tab-panel { margin-top: 14px; }
    .ops-filters {
        display: flex;
        flex-wrap: wrap;
        align-items: flex-end;
        justify-content: space-between;
        gap: 12px 16px;
        width: 100%;
    }
    .ops-filter-grid {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px;
        flex: 1 1 560px;
    }
    .ops-filter-grid-5 {
        grid-template-columns: repeat(5, minmax(0, 1fr));
    }
    .ops-filter-bar-actions {
        display: flex;
        align-items: center;
        gap: 8px;
        margin-left: auto;
        flex: none;
    }
    .ops-filter-count {
        padding: 3px 10px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-muted);
        font-size: 0.76rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .ops-table { border-radius: 14px; }
    .ops-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .ops-table .ui-table th,
    .ops-table .ui-table td { padding: 11px 12px; }
    .ops-date {
        font-variant-numeric: tabular-nums;
        color: var(--color-muted);
    }
    .ops-col-actions { text-align: left !important; width: 96px; }
    .ops-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
    .ops-actions form { display: inline-flex; margin: 0; }
    /* Assign assets bulk modal */
    .ui-dialog:has(.assign-bulk-form) {
        width: min(100vw - 2rem, 620px);
    }
    .assign-picker-field {
        margin: 0;
        padding: 0;
        border: 0;
    }
    .assign-picker-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 10px;
        margin-bottom: 6px;
    }
    .assign-picker-head .ui-label { margin: 0; }
    .assign-picker-count {
        padding: 2px 10px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.72rem;
        font-weight: 650;
        font-variant-numeric: tabular-nums;
    }
    .assign-picker-box {
        border: 1px solid var(--color-border);
        border-radius: 12px;
        background: var(--color-surface);
        overflow: hidden;
        transition: border-color 140ms ease, box-shadow 140ms ease;
    }
    .assign-picker-box:focus-within {
        border-color: var(--color-primary);
        box-shadow: 0 0 0 3px rgb(79 119 232 / 14%);
    }
    .assign-picker-search {
        display: flex;
        align-items: center;
        gap: 8px;
        padding: 8px 12px;
        border-bottom: 1px solid var(--color-border);
        background: var(--color-surface-muted);
        color: var(--color-subtle);
    }
    .assign-picker-search .icon {
        width: 15px;
        height: 15px;
        flex: none;
    }
    .assign-picker-search input {
        width: 100%;
        border: 0;
        background: transparent;
        color: var(--color-ink);
        font: inherit;
        font-size: 0.86rem;
        outline: none;
    }
    .assign-picker-list {
        min-height: 52px;
        padding: 4px;
    }
    .assign-picker-option {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 7px 10px;
        border-radius: 8px;
        cursor: pointer;
        font-size: 0.86rem;
        color: var(--color-ink);
        transition: background-color 120ms ease;
    }
    .assign-picker-option[hidden] { display: none !important; }
    .assign-picker-empty[hidden] { display: none !important; }
    .assign-picker-option:hover {
        background: var(--color-surface-muted);
    }
    .assign-picker-option:has(input:checked) {
        background: var(--color-primary-soft);
    }
    .assign-picker-option input[type="checkbox"] {
        width: 15px;
        height: 15px;
        accent-color: var(--color-primary);
        flex: none;
        margin: 0;
    }
    .assign-picker-code {
        flex: none;
        padding: 1px 7px;
        border-radius: 6px;
        background: var(--color-surface-muted);
        color: var(--color-muted);
        font-size: 0.74rem;
        font-weight: 650;
    }
    .assign-picker-option:has(input:checked) .assign-picker-code {
        background: rgb(255 255 255 / 75%);
        color: var(--color-primary-ink);
    }
    .assign-picker-name {
        min-width: 0;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        font-weight: 500;
    }
    .assign-picker-empty {
        display: block;
        padding: 16px 12px;
        text-align: center;
        color: var(--color-muted);
        font-size: 0.84rem;
    }
    .assign-picker-pager {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 6px 10px;
        border-top: 1px solid var(--color-border);
        background: var(--color-surface-muted);
        font-size: 0.76rem;
        color: var(--color-muted);
    }
    .assign-picker-pager[hidden] { display: none !important; }
    .assign-pager-controls {
        display: inline-flex;
        align-items: center;
        gap: 6px;
    }
    .assign-pager-page {
        min-width: 44px;
        text-align: center;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        color: var(--color-ink);
    }
    .assign-selected-bar {
        margin-top: 8px;
        max-height: 74px;
        overflow-y: auto;
    }
    .assign-selected-chips {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        list-style: none;
        margin: 0;
        padding: 0;
    }
    .assign-selected-chips li {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 2px 6px 2px 10px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.74rem;
        font-weight: 600;
    }
    .assign-chip-remove {
        display: inline-grid;
        place-items: center;
        width: 16px;
        height: 16px;
        padding: 0;
        border: 0;
        border-radius: 999px;
        background: rgb(0 0 0 / 8%);
        color: inherit;
        font: inherit;
        font-size: 0.8rem;
        line-height: 1;
        cursor: pointer;
    }
    .assign-chip-remove:hover {
        background: rgb(0 0 0 / 18%);
    }
    .assign-target-slot { min-width: 0; }
    .assign-target-slot[hidden] { display: none; }
    .assign-target-slot .ui-field { margin: 0; }

    @media (max-width: 960px) {
        .ops-filter-grid,
        .ops-filter-grid-5 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
    }
    @media (max-width: 560px) {
        .ops-filter-grid,
        .ops-filter-grid-5 { grid-template-columns: 1fr; }
    }
</style>
