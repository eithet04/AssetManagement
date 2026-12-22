@php
    $canEditStatus = in_array($role, ['admin', 'asset_controller'], true);
    $canAssignHere = false;
    $hasActions = $canEditStatus || $canAssignHere;
@endphp

<x-page-header :title="$pageTitle" />

<x-flash-messages />

<x-table class="status-condition-table" :caption="$role === 'manager' ? 'Department assets' : 'Current asset register'" :id="session('edited_asset_id') && ! $assets->contains('id', session('edited_asset_id')) ? 'asset-row-'.session('edited_asset_id') : null">
    <x-slot:toolbar>
        <x-filter-bar :action="route('operations.status')" :active="collect($statusFilters)->filter(fn ($value) => filled($value))->isNotEmpty()" id="status-filters">
            <x-form.field name="q" label="Search" type="search" :value="$statusFilters['q'] ?? ''" placeholder="Code, name or serial" id="status-filter-q" />
            <x-form.field name="category_id" label="Item" type="select" :options="$statusCategories" placeholder="All items" :value="$statusFilters['category_id'] ?? ''" id="status-filter-category" />
            <x-form.field name="status" label="Status" type="select" :options="$statusOptions" placeholder="All statuses" :value="$statusFilters['status'] ?? ''" id="status-filter-status" />
            <x-form.field name="condition" label="Condition" type="select" :options="['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance']" placeholder="All conditions" :value="$statusFilters['condition'] ?? ''" id="status-filter-condition" />
        </x-filter-bar>
    </x-slot:toolbar>
    <thead>
        <tr>
            <th>Asset</th>
            <th>Item</th>
            <th>Employee</th>
            <th>Status</th>
            <th>Condition</th>
            @if ($hasActions)
                <th class="status-col-actions">Actions</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @forelse ($assets as $asset)
            @php
                $isLocationAssigned = $asset->currentAssignment?->assignment_type === 'location';
                $employeeName = $isLocationAssigned ? null : $formatName($asset->currentEmployee);
                $holderLabel = $isLocationAssigned ? $asset->currentAssignment->location?->name : $employeeName;
                $locationName = $isLocationAssigned ? $asset->currentAssignment->location?->name : $asset->location?->name;
            @endphp
            <tr id="asset-row-{{ $asset->id }}">
                <td>
                    <div class="ui-asset-cell">
                        <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($asset->category)" /></span>
                        <span>
                            <span class="ui-cell-main">{{ $asset->name }}</span>
                            <span class="ui-cell-sub ui-code">{{ $asset->asset_code }}</span>
                        </span>
                    </div>
                </td>
                <td>
                    <span class="asset-category-pill">{{ $asset->category?->name ?? '—' }}</span>
                    <span class="ui-cell-sub">{{ $locationName ?: 'Unassigned' }}</span>
                </td>
                <td>
                    @if ($employeeName)
                        <span class="ui-cell-main">{{ $employeeName }}</span>
                    @elseif ($isLocationAssigned)
                        <span class="ui-muted">—</span>
                    @else
                        <span class="ui-muted">{{ $locationName ? '—' : 'Unassigned' }}</span>
                    @endif
                </td>
                <td><x-badge :status="$asset->display_status" /></td>
                <td><x-badge :status="$asset->condition" /></td>
                @if ($hasActions)
                    <td class="status-col-actions">
                        <div class="status-actions">
                            @if ($canAssignHere && $asset->status === 'available' && in_array($asset->condition, \App\Models\Asset::ASSIGNABLE_CONDITIONS, true))
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    type="button"
                                    data-dialog-open="asset-assign"
                                    data-fill-asset_id="{{ $asset->id }}"
                                    data-fill-text-asset="{{ $asset->asset_code.' · '.$asset->name }}"
                                    aria-label="Assign"
                                >
                                    <x-icon name="assignments" />
                                </button>
                            @elseif ($canRecordReturns && $canAssignHere && $asset->status === 'assigned')
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    type="button"
                                    data-dialog-open="asset-return"
                                    data-fill-asset_id="{{ $asset->id }}"
                                    data-fill-text-asset="{{ $asset->asset_code.' · '.$asset->name.' from '.($holderLabel ?? '—') }}"
                                    data-fill-hide-reason="1"
                                    aria-label="Return"
                                >
                                    <x-icon name="returns" />
                                </button>
                            @endif
                            @if ($canEditStatus && $asset->status !== 'disposed')
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    type="button"
                                    data-dialog-open="status-{{ $asset->id }}"
                                    aria-label="Edit condition"
                                >
                                    <x-icon name="edit" />
                                </button>
                            @endif
                        </div>
                    </td>
                @endif
            </tr>
        @empty
            <x-table.empty :colspan="$hasActions ? 6 : 5" title="No assets to show." />
        @endforelse
    </tbody>
    <x-slot:footer>{{ $assets->links() }}</x-slot:footer>
</x-table>

@if ($canEditStatus)
    @foreach ($assets as $asset)
        @php($scope = 'status-'.$asset->id)
        <x-dialog-form :id="$scope" class="asset-action-form" title="Edit asset condition" :action="route('operations.status.update', ['asset' => $asset, 'list' => [...$statusFilters, 'page' => $assets->currentPage()]])" method="PUT" size="sm">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon" aria-hidden="true"><x-icon :name="\App\Support\AssetIcon::for($asset->category)" /></span>
                <div class="asset-action-target-meta">
                    <span>Asset</span>
                    <strong>{{ $asset->asset_code }} · {{ $asset->name }}</strong>
                </div>
                <x-badge :status="$asset->display_status" style="margin-left: auto; flex: none;" />
            </div>
            <x-form.field :scope="$scope" name="condition" label="Condition" type="select" :options="$conditionOptions" :value="$asset->condition" :wide="true" required />
            <x-form.field :scope="$scope" name="remarks" label="Reason" maxlength="5000" placeholder="Optional reason for change" :wide="true" />
        </x-dialog-form>
    @endforeach
@endif

@if ($canAssignHere)
    @include('operations.partials.asset-action-dialogs', [
        'actionDialogs' => $canRecordReturns ? ['assign', 'return'] : ['assign'],
        'redirectTo' => 'status',
        'actionEmployees' => $employees,
        'actionDepartments' => $departments,
    ])
@endif

<style>
    .status-condition-table { border-radius: 14px; }
    .status-condition-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .status-condition-table .ui-table th,
    .status-condition-table .ui-table td { padding: 12px 14px; }
    .status-col-actions { text-align: left !important; width: 100px; }
    .status-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
</style>
