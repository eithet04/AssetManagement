{{-- Returns. Shown on its own, or under Assignments ($embedded = true). --}}
@php
    $returnStatusOptions = [
        'available' => 'Available: no active assignment',
        'send_to_it' => 'Report for maintenance review',
    ];
    $editReturnStatusOptions = ['available' => 'Available (not assigned)'];
@endphp

@unless ($embedded ?? false)
    <x-page-header :title="$pageTitle" />
    <x-flash-messages />
@endunless

@if ($canRecordReturns)
<div class="ops-tab-panel" id="returns" data-tab-panel role="tabpanel" aria-labelledby="tab-returns">
    <x-table caption="Active assignments" class="ops-table">
        <thead>
            <tr>
                <th>Asset</th>
                <th>Assigned to</th>
                <th>Assigned</th>
                <th class="ops-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($openAssignments as $assignment)
                <tr>
                    <td>
                        <div class="ui-asset-cell">
                            <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($assignment->asset?->category)" /></span>
                            <span>
                                <span class="ui-cell-main">{{ $assignment->asset?->name }}</span>
                                <span class="ui-cell-sub ui-code">{{ $assignment->asset?->asset_code }}</span>
                            </span>
                        </div>
                    </td>
                    <td>
                        <span class="ui-cell-main">{{ $assignment->assignment_type === 'location' ? $assignment->location?->name : $formatName($assignment->employee) }}</span>
                        <span class="ui-cell-sub">{{ ucfirst($assignment->assignment_type ?? 'employee') }}</span>
                    </td>
                    <td class="ops-date">{{ $assignment->assigned_at?->format('M j, Y') }}</td>
                    <td class="ops-col-actions">
                        <div class="ops-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                data-dialog-open="return-{{ $assignment->id }}"
                                aria-label="Record return"
                            >
                                <x-icon name="returns" />
                            </button>
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="4" title="There are no active assignments to return." />
            @endforelse
        </tbody>
    </x-table>
</div>
@endif

<div class="ops-tab-panel" id="return-history" data-tab-panel role="tabpanel" aria-labelledby="tab-return-history">
    <x-table caption="Return history" class="ops-table">
        <thead>
            <tr>
                <th>Asset</th>
                <th>Returned from</th>
                <th>Destination</th>
                <th>Recorded by</th>
                <th>Returned</th>
                <th>Condition</th>
                <th>Next status</th>
                @if ($canRecordReturns)
                    <th class="ops-col-actions">Actions</th>
                @endif
            </tr>
        </thead>
        <tbody>
            @forelse ($returns as $return)
                <tr>
                    <td>
                        <span class="ui-cell-main">{{ $return->asset?->name }}</span>
                        <span class="ui-cell-sub ui-code">{{ $return->asset?->asset_code }}</span>
                    </td>
                    <td>{{ $return->assetAssignment?->location?->name ?? $formatName($return->assetAssignment?->employee) ?? '—' }}</td>
                    <td>{{ $return->returnLocation?->name ?? '—' }}</td>
                    <td>{{ $return->receivedBy?->name ?? '—' }}</td>
                    <td class="ops-date">{{ $return->returned_at?->format('M j, Y') }}</td>
                    <td><x-badge :status="$return->returned_condition" /></td>
                    <td><x-badge :status="$return->next_status" /></td>
                    @if ($canRecordReturns)
                        <td class="ops-col-actions">
                            <div class="ops-actions">
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    type="button"
                                    data-dialog-open="edit-return-{{ $return->id }}"
                                    aria-label="Edit"
                                >
                                    <x-icon name="edit" />
                                </button>
                                <x-delete-button
                                    :action="route('operations.records.destroy', ['type' => 'return', 'record' => $return->id])"
                                    label="Undo"
                                    confirm="Undo this return? If there are no dependent transactions, the return is soft-deleted and the asset's prior assignment is restored."
                                    icon="returns"
                                    class="ui-icon-btn is-danger"
                                    aria-label="Undo"
                                />
                            </div>
                        </td>
                    @endif
                </tr>
            @empty
                <x-table.empty :colspan="$canRecordReturns ? 8 : 7" title="No asset returns have been recorded." />
            @endforelse
        </tbody>
        <x-slot:footer>{{ $returns->links() }}</x-slot:footer>
    </x-table>
</div>

@if ($canRecordReturns)
@foreach ($openAssignments as $assignment)
    @php($scope = 'return-'.$assignment->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Record return" :action="route('operations.returns.store', $assignment)" submit="Record return">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="returns" /></span>
            <div class="asset-action-target-meta">
                <span>Returning asset</span>
                <strong>{{ $assignment->asset?->asset_code }} · {{ $assignment->asset?->name }}</strong>
            </div>
        </div>
        <x-form.field :scope="$scope" name="returned_at" label="Return date" type="date" :value="now()->toDateString()" required />
        <x-form.field :scope="$scope" name="return_location_id" label="Return location" type="select" :options="$locations->pluck('name', 'id')->all()" :value="$assignment->location_id" placeholder="Select location" required />
        <x-form.field :scope="$scope" name="returned_condition" label="Condition" type="select" :options="array_intersect_key($conditionOptions, array_flip(['good', 'fair', 'damaged']))" required />
        <x-form.field :scope="$scope" name="next_status" label="What happens next" type="select" :options="$returnStatusOptions" placeholder="Choose next step" required />
        <x-form.field :scope="$scope" name="remarks" label="Remarks" placeholder="Optional remarks" maxlength="5000" :wide="true" />
    </x-dialog-form>
@endforeach

@foreach ($returns as $return)
    @php($scope = 'edit-return-'.$return->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit return" :action="route('operations.records.update', ['type' => 'return', 'record' => $return->id])" method="PUT">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="returns" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong>{{ $return->asset?->asset_code }} · {{ $return->asset?->name }}</strong>
            </div>
        </div>
        <x-form.field :scope="$scope" name="returned_at" label="Return date" type="date" :value="$return->returned_at?->format('Y-m-d')" required />
        <x-form.field :scope="$scope" name="return_location_id" label="Return location" type="select" :options="$locations->pluck('name', 'id')->all()" :value="$return->return_location_id" placeholder="Select location" required />
        <x-form.field :scope="$scope" name="returned_condition" label="Condition" type="select" :options="$conditionOptions" :value="$return->returned_condition" />
        <x-form.field :scope="$scope" name="next_status" label="Next status" type="select" :options="$editReturnStatusOptions" :value="$return->next_status" />
        <x-form.field :scope="$scope" name="remarks" label="Remarks" :value="$return->remarks" placeholder="Optional remarks" maxlength="5000" :wide="true" />
    </x-dialog-form>
@endforeach
@endif
