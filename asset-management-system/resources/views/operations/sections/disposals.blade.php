@php
    $canDispose = in_array($role, ['admin', 'asset_controller'], true);
    $activeDisposalMethodOptions = ($disposalMethods ?? collect())->where('is_active', true)->pluck('name', 'id')->all();
    $activeDisposalReasonOptions = ($disposalReasons ?? collect())->where('is_active', true)->pluck('name', 'id')->all();
@endphp

<x-page-header :title="$pageTitle">
    @if ($canDispose)
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.disposal-reasons') }}"><x-icon name="file-text" /> Disposal reasons</a>
            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.disposal-methods') }}"><x-icon name="sliders" /> Disposal methods</a>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="record-disposal"><x-icon name="plus" /> Record disposal</button>
        </x-slot:actions>
    @endif
</x-page-header>

<x-flash-messages />

<x-table caption="Asset disposals" class="disposal-table">
    <thead>
        <tr>
            <th>Asset</th>
            <th>Reason</th>
            <th>Method</th>
            <th>Date</th>
            <th>Performed by</th>
            @if ($canDispose)
                <th class="ui-col-actions">Actions</th>
            @endif
        </tr>
    </thead>
    <tbody>
        @forelse ($disposals as $disposal)
            <tr>
                <td>
                    <span class="ui-cell-main">{{ $disposal->asset?->name }}</span>
                    <span class="ui-cell-sub ui-code">{{ $disposal->asset?->asset_code }}</span>
                </td>
                <td>
                    <span class="ui-cell-main">{{ $disposal->reason_label }}</span>
                    @if ($disposal->remarks)
                        <span class="ui-cell-sub">{{ $disposal->remarks }}</span>
                    @endif
                </td>
                <td>{{ $disposal->method_label }}</td>
                <td>{{ $disposal->disposed_at?->format('M j, Y') ?? '—' }}</td>
                <td>{{ $disposal->performedBy?->name ?? $disposal->reviewedBy?->name ?? '—' }}</td>
                @if ($canDispose)
                    <td class="ui-col-actions">
                        <div class="ui-actions disposal-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                data-dialog-open="edit-disposal-{{ $disposal->id }}"
                                aria-label="Edit"
                            >
                                <x-icon name="edit" />
                            </button>
                            <x-delete-button
                                :action="route('operations.records.destroy', ['type' => 'disposal', 'record' => $disposal->id])"
                                label="Delete"
                                title="Soft-delete this disposal?"
                                confirm="The disposal is removed from current totals, but its original record remains in audit history."
                                icon="trash"
                                class="ui-icon-btn is-danger"
                                aria-label="Delete"
                            />
                        </div>
                    </td>
                @endif
            </tr>
        @empty
            <x-table.empty :colspan="$canDispose ? 6 : 5" title="No disposals recorded.">
                @if ($canDispose)
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="record-disposal"><x-icon name="plus" /> Record disposal</button>
                @endif
            </x-table.empty>
        @endforelse
    </tbody>
    <x-slot:footer>{{ $disposals->links() }}</x-slot:footer>
</x-table>

@if ($canDispose)
    @foreach ($disposals as $disposal)
        @php($scope = 'edit-disposal-'.$disposal->id)
        <x-dialog-form :id="$scope" class="asset-action-form" title="Edit disposal" :action="route('operations.records.update', ['type' => 'disposal', 'record' => $disposal->id])" method="PUT">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="disposals" /></span>
                <div class="asset-action-target-meta">
                    <span>Asset</span>
                    <strong>{{ $disposal->asset?->asset_code }} · {{ $disposal->asset?->name }}</strong>
                </div>
            </div>
            @php($editReasonOptions = $activeDisposalReasonOptions + ($disposal->disposalReason ? [$disposal->disposal_reason_id => $disposal->disposalReason->name] : []))
            @php($editMethodOptions = $activeDisposalMethodOptions + ($disposal->disposalMethod ? [$disposal->disposal_method_id => $disposal->disposalMethod->name] : []))
            <x-form.field :scope="$scope" name="disposal_reason_id" label="Disposal reason" type="select" :options="$editReasonOptions" :value="$disposal->disposal_reason_id" placeholder="Select reason" required />
            <x-form.field :scope="$scope" name="disposal_method_id" label="Disposal method" type="select" :options="$editMethodOptions" :value="$disposal->disposal_method_id" required />
            <x-form.field :scope="$scope" name="disposed_at" label="Disposal date" type="date" :value="$disposal->disposed_at?->format('Y-m-d')" required :wide="true" />
            <x-form.field :scope="$scope" name="remarks" label="Remarks" type="textarea" rows="2" placeholder="Optional details about this disposal" :value="$disposal->remarks ?? ($disposal->disposal_reason_id ? null : $disposal->reason)" :wide="true" />
        </x-dialog-form>
    @endforeach

    <x-dialog-form id="record-disposal" class="asset-action-form" title="Record asset disposal" :action="route('operations.disposals.store')" submit="Confirm disposal">
        <x-form.field
            scope="record-disposal"
            name="asset_id"
            label="Asset"
            type="select"
            :options="$assets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' · '.$asset->name])->all()"
            placeholder="Select an asset"
            required
            :wide="true"
            data-searchable
        />
        <x-form.field scope="record-disposal" name="disposal_reason_id" label="Disposal reason" type="select" :options="$activeDisposalReasonOptions" placeholder="Select reason" required />
        <x-form.field scope="record-disposal" name="disposal_method_id" label="Disposal method" type="select" :options="$activeDisposalMethodOptions" placeholder="Select method" required />
        <x-form.field scope="record-disposal" name="disposed_at" label="Disposal date" type="date" :value="now()->toDateString()" required :wide="true" />
        <x-form.field scope="record-disposal" name="remarks" label="Remarks" type="textarea" rows="2" placeholder="Optional details about this disposal" :wide="true" />
        <label class="disposal-confirm-check ui-field-full">
            <input type="checkbox" name="confirm" value="1" required>
            <span>I confirm this asset is being permanently disposed of.</span>
        </label>
    </x-dialog-form>
@endif

<style>
    .disposal-actions {
        justify-content: flex-start;
    }
    .disposal-confirm-check {
        display: flex;
        align-items: center;
        gap: 10px;
        padding: 11px 14px;
        border: 1px solid color-mix(in srgb, var(--color-danger) 24%, var(--color-border));
        border-radius: var(--radius-md);
        background: color-mix(in srgb, var(--color-danger-soft) 55%, var(--color-surface));
        color: var(--color-ink);
        font-size: var(--text-sm);
        font-weight: 500;
        cursor: pointer;
    }
    .disposal-confirm-check input[type="checkbox"] {
        width: 16px;
        height: 16px;
        margin: 0;
        accent-color: var(--color-danger);
        flex: none;
    }
</style>
