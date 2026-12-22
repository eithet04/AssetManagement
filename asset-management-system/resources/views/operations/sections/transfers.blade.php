{{-- Transfers: a tab on the Asset operations page (Phase 11). Admin only for creating transfers. --}}
<div class="ops-tab-panel" id="transfers" data-tab-panel role="tabpanel" aria-labelledby="tab-transfers">
<x-table caption="Transfer history" id="transfer-history" class="ops-table">
    <thead><tr><th>Asset</th><th>From</th><th>To</th><th>Date</th><th>Reason</th>@if ($canTransferAssets)<th class="ops-col-actions">Actions</th>@endif</tr></thead>
    <tbody>
        @forelse ($transfers as $transfer)
            <tr>
                <td><span class="ui-cell-main">{{ $transfer->asset?->name }}</span><span class="ui-cell-sub ui-code">{{ $transfer->asset?->asset_code }}</span></td>
                <td><span class="ui-cell-main">{{ $formatName($transfer->previousAssignment?->employee) ?: '—' }}</span><span class="ui-cell-sub">{{ $transfer->previousAssignment?->location?->name ?? 'No location' }}</span></td>
                <td><span class="ui-cell-main">{{ $formatName($transfer->employee) ?: '—' }}</span><span class="ui-cell-sub">{{ $transfer->location?->name ?? 'No location' }}</span></td>
                <td class="ops-date"><span class="ui-cell-main">{{ $transfer->assigned_at?->format('M j, Y') }}</span><span class="ui-cell-sub">by {{ $transfer->assignedBy?->name ?? '—' }}</span></td>
                <td>{{ $transfer->transfer_reason }}</td>
                @if ($canTransferAssets)
                    <td class="ops-col-actions">
                        <div class="ops-actions">
                            <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn" type="button" data-dialog-open="edit-transfer-{{ $transfer->id }}" aria-label="Edit">
                                <x-icon name="edit" />
                            </button>
                            <x-delete-button
                                :action="route('operations.records.destroy', ['type' => 'transfer', 'record' => $transfer->id])"
                                label="Delete"
                                confirm="Delete this transfer? If it has no later transactions, the asset will return to its previous holder. The record will remain in history."
                                icon="disposals"
                                class="ui-icon-btn is-danger"
                                aria-label="Delete"
                            />
                        </div>
                    </td>
                @endif
            </tr>
        @empty
            <x-table.empty :colspan="$canTransferAssets ? 6 : 5" title="No asset transfers have been recorded.">@if ($canTransferAssets)<button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="transfer-asset"><x-icon name="transfers" /> Transfer asset</button>@endif</x-table.empty>
        @endforelse
    </tbody>
    <x-slot:footer>{{ $transfers->links() }}</x-slot:footer>
</x-table>
</div>

@if ($canTransferAssets)
<x-dialog-form id="transfer-asset" class="asset-action-form" title="Transfer an asset" :action="route('operations.transfers.store')" submit="Record transfer">
    <x-form.field scope="transfer-asset" name="asset_id" label="Asset" type="select" data-searchable :wide="true" required
        :options="$transferAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' — '.$asset->name])->all()" placeholder="Select asset" />
    <x-form.field scope="transfer-asset" name="to_employee_id" label="New employee" type="select" data-searchable :wide="true"
        :options="$employees->mapWithKeys(fn ($employee) => [$employee->id => $formatName($employee)])->all()" placeholder="Assign to location (no employee)" />
    <x-form.field scope="transfer-asset" name="to_location_id" label="New location" type="select" :options="$locations->pluck('name', 'id')->all()" placeholder="Select location" />
    <x-form.field scope="transfer-asset" name="transferred_at" label="Transfer date" type="date" :value="now()->toDateString()" required />
    <x-form.field scope="transfer-asset" name="reason" label="Reason" type="textarea" rows="2" placeholder="Enter reason for transfer" maxlength="5000" required :wide="true" />
</x-dialog-form>
@endif

@if ($canTransferAssets)
@foreach ($transfers as $transfer)
    @php($scope = 'edit-transfer-'.$transfer->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit transfer" :action="route('operations.records.update', ['type' => 'transfer', 'record' => $transfer->id])" method="PUT">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="transfers" /></span>
            <div class="asset-action-target-meta">
                <span>Asset</span>
                <strong>{{ $transfer->asset?->asset_code }} · {{ $transfer->asset?->name }}</strong>
            </div>
        </div>
        <x-form.field :scope="$scope" name="to_employee_id" label="New employee" type="select" data-searchable :wide="true" :options="$employees->mapWithKeys(fn ($employee) => [$employee->id => $formatName($employee)])->all()" :value="$transfer->employee_id" placeholder="Assign to location (no employee)" />
        <x-form.field :scope="$scope" name="to_location_id" label="New location" type="select" :options="$locations->pluck('name', 'id')->all()" :value="$transfer->location_id" placeholder="Select location" />
        <x-form.field :scope="$scope" name="transferred_at" label="Transfer date" type="date" :value="$transfer->assigned_at?->format('Y-m-d')" required />
        <x-form.field :scope="$scope" name="reason" label="Reason" type="textarea" rows="2" :value="$transfer->transfer_reason" maxlength="5000" required :wide="true" />
    </x-dialog-form>
@endforeach
@endif
