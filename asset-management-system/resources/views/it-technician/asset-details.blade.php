@extends('it-technician.layout')

@section('breadcrumb', 'Asset details')
@section('content')
    <x-page-header :title="$asset->name" :description="$asset->asset_code.' · '.($asset->category?->name ?? 'No item assigned')">
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('it.dashboard') }}#asset-overview"><x-icon name="chevron-left" /> Back to assets</a>
            @if ($canViewHistory)<a class="ui-btn ui-btn-secondary" href="{{ route('assets.lifecycle', $asset) }}">Lifecycle timeline</a>@endif
            <a class="ui-btn ui-btn-primary" href="#inspect"><x-icon name="inspection" /> Record inspection</a>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <div class="ui-split">
        <x-card title="Asset record">
            <dl class="ui-details">
                <div><dt>Asset code</dt><dd>{{ $asset->asset_code }}</dd></div>
                <div><dt>Asset name</dt><dd>{{ $asset->name }}</dd></div>
                <div><dt>Item</dt><dd>{{ $asset->category?->name ?? '—' }}</dd></div>
                @if ($canViewSensitiveDetails)<div><dt>Serial number</dt><dd>{{ $asset->serial_number ?? '—' }}</dd></div>@endif
                <div><dt>Department</dt><dd>{{ $departmentName ?? '—' }}</dd></div>
                <div><dt>Location</dt><dd>{{ $asset->location?->name ?? '—' }}</dd></div>
                @if ($canViewCurrentHolder)<div><dt>Current holder</dt><dd>{{ $asset->currentEmployee ? trim($asset->currentEmployee->first_name.' '.$asset->currentEmployee->last_name) : '—' }}</dd></div>@endif
                @if ($canViewSensitiveDetails)<div><dt>Purchase date</dt><dd>{{ $asset->purchase_date?->format('M j, Y') ?? '—' }}</dd></div>@endif
            </dl>
        </x-card>

        <x-card title="Condition and status">
            <dl class="ui-details">
                <div><dt>Current condition</dt><dd><x-badge :status="$asset->condition" /></dd></div>
                <div><dt>Current status</dt><dd><x-badge :status="$asset->display_status" /></dd></div>
                <div><dt>Last inspection</dt><dd>{{ $lastInspection?->occurred_at?->format('M j, Y H:i') ?? 'No inspection recorded' }}</dd></div>
                <div><dt>Last technical note</dt><dd>{{ $lastInspection?->details['technical_notes'] ?? '—' }}</dd></div>
            </dl>
        </x-card>
    </div>

    <x-card title="Record technical inspection" description="Every inspection is kept in the asset history. The asset status can’t be changed here." id="inspect">
        <form method="POST" action="{{ route('it.inspections.store', $asset) }}">
            @csrf
            <div class="ui-form-grid">
                <x-form.field name="condition" label="Updated condition" type="select" :options="['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance']" :value="$asset->condition" required />
                <x-form.field name="technical_notes" label="Technical notes / reason" type="textarea" maxlength="5000" required :wide="true" />
            </div>
            <div class="ui-form-actions">
                <button class="ui-btn ui-btn-primary" type="submit" data-confirm="Record this technical inspection?" data-confirm-title="Record inspection?" data-confirm-button="Record inspection" data-confirm-tone="primary">Save inspection</button>
            </div>
        </form>
    </x-card>

    @if ($canViewHistory)
        <x-card title="Technical and asset history" description="Inspection, maintenance, registration and other events for this asset." id="asset-history">
            <x-table caption="Asset history">
                <thead><tr><th>Date</th><th>Event</th><th>Details</th><th>Recorded by</th></tr></thead>
                <tbody>
                    @forelse ($historyRows as $history)
                        <tr>
                            <td>{{ $history['date']?->format('M j, Y H:i') }}</td>
                            <td>{{ ucwords($history['event']) }}</td>
                            <td>{{ is_array($history['details']) ? implode(' · ', $history['details']) : $history['details'] }}</td>
                            <td>{{ $history['user'] ?? '—' }}</td>
                        </tr>
                    @empty
                        <x-table.empty colspan="4" title="No history recorded for this asset." icon="history" />
                    @endforelse
                </tbody>
            </x-table>
        </x-card>
    @endif
@endsection
