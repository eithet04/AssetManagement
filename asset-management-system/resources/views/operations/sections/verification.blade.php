@php
    $findingOptions = ['verified' => 'Verified', 'missing' => 'Missing', 'mismatch' => 'Mismatch', 'unregistered' => 'Unregistered'];
    // Phase 11: only the Asset Controller opens this page and checks assets.
    $canVerify = $role === 'asset_controller';
@endphp

<x-page-header :title="$pageTitle" :description="$canVerify ? $descriptions['verification'] : 'Results of the physical checks the Asset Controller records. View only.'">
    @if ($canVerify)
        <x-slot:actions>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="record-check"><x-icon name="plus" /> Record check</button>
        </x-slot:actions>
    @endif
</x-page-header>

<x-flash-messages />

<x-table caption="Asset checks">
    <thead><tr><th>Date</th><th>Expected asset</th><th>Observed code</th><th>Finding</th><th>Notes</th><th class="ui-col-actions"><span class="sr-only">Actions</span></th></tr></thead>
    <tbody>
        @forelse ($verificationSessions as $session)
            @forelse ($session->items as $item)
                <tr>
                    <td><span class="ui-cell-main">{{ $session->verified_at?->format('M j, Y') }}</span><span class="ui-cell-sub">by {{ $session->verifier?->name }}</span></td>
                    <td><span class="ui-code">{{ $item->asset?->asset_code ?? '—' }}</span></td>
                    <td><span class="ui-code">{{ $item->observed_asset_code ?? '—' }}</span></td>
                    <td><x-badge :status="$item->finding" /></td>
                    <td>{{ $item->notes ?? $session->notes }}</td>
                    <td class="ui-col-actions">
                        <div class="ui-actions">
                            @if ($canVerify)
                            <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn" type="button" data-dialog-open="edit-check-{{ $item->id }}" aria-label="Edit"><x-icon name="edit" /></button>
                            <x-delete-button :action="route('operations.records.destroy', ['type' => 'verification', 'record' => $item->id])" confirm="Permanently delete this verification finding?" icon="trash" class="ui-icon-btn is-danger" aria-label="Delete" />
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="6" class="ui-muted">No findings in the {{ $session->verified_at?->format('M j, Y') }} check.</td></tr>
            @endforelse
        @empty
            <x-table.empty colspan="6" title="No asset verifications recorded." message="The Asset Controller records physical checks to confirm assets are where the register says.">@if ($canVerify)<button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="record-check"><x-icon name="plus" /> Record check</button>@endif</x-table.empty>
        @endforelse
    </tbody>
    <x-slot:footer>{{ $verificationSessions->links() }}</x-slot:footer>
</x-table>

<x-dialog-form id="record-check" title="Record an asset check" description="Record the verifier and flag missing, mismatched or unregistered equipment." :action="route('operations.verification.store')" submit="Save verification">
    <x-form.field scope="record-check" name="finding" label="Finding" type="select" :options="$findingOptions" required />
    <x-form.field scope="record-check" name="verified_at" label="Verified date" type="date" :value="now()->toDateString()" required />
    <x-form.field scope="record-check" name="asset_id" label="Expected asset" type="select" data-searchable :options="$assets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' · '.$asset->name])->all()" placeholder="Not registered / not applicable" :wide="true" />
    <x-form.field scope="record-check" name="observed_asset_code" label="Observed asset code" maxlength="255" />
    <x-form.field scope="record-check" name="notes" label="Notes" maxlength="5000" />
</x-dialog-form>

@foreach ($verificationSessions as $session)
    @foreach ($session->items as $item)
        @php($scope = 'edit-check-'.$item->id)
        <x-dialog-form :id="$scope" title="Edit check" :action="route('operations.records.update', ['type' => 'verification', 'record' => $item->id])" method="PUT">
            <x-form.field :scope="$scope" name="verified_at" label="Date" type="date" :value="$session->verified_at?->format('Y-m-d')" required />
            <x-form.field :scope="$scope" name="finding" label="Finding" type="select" :options="$findingOptions" :value="$item->finding" />
            <x-form.field :scope="$scope" name="observed_asset_code" label="Observed code" :value="$item->observed_asset_code" maxlength="255" />
            <x-form.field :scope="$scope" name="notes" label="Notes" :value="$item->notes" maxlength="5000" />
        </x-dialog-form>
    @endforeach
@endforeach
