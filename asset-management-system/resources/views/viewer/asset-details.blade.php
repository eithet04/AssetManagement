@extends('viewer.layout')

@section('breadcrumb', 'Asset details')

@section('content')
    <x-page-header :title="$asset->name" :description="$asset->asset_code.' · '.($asset->category?->name ?? 'No item assigned')">
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('viewer.dashboard') }}#asset-overview"><x-icon name="chevron-left" /> Back to overview</a>
        </x-slot:actions>
    </x-page-header>

    <x-card title="Asset details" description="What you can see here depends on your viewer permissions.">
        <x-slot:actions><x-badge :status="$asset->display_status" /></x-slot:actions>
        <dl class="ui-details">
            <div><dt>Asset code</dt><dd>{{ $asset->asset_code }}</dd></div>
            <div><dt>Asset name</dt><dd>{{ $asset->name }}</dd></div>
            <div><dt>Item</dt><dd>{{ $asset->category?->name ?? '—' }}</dd></div>
            @if ($canViewSensitiveDetails)<div><dt>Serial number</dt><dd>{{ $asset->serial_number ?: '—' }}</dd></div>@endif
            @if ($canViewSensitiveDetails)<div><dt>Purchase date</dt><dd>{{ $asset->purchase_date?->format('M j, Y') ?? '—' }}</dd></div>@endif
            <div><dt>Department</dt><dd>{{ $departmentName ?? '—' }}</dd></div>
            <div><dt>Location</dt><dd>{{ $asset->location?->name ?? '—' }}</dd></div>
            <div><dt>Current condition</dt><dd><x-badge :status="$asset->condition" /></dd></div>
            <div><dt>Current status</dt><dd><x-badge :status="$asset->display_status" /></dd></div>
            @if ($canViewCurrentHolder)<div><dt>Current holder</dt><dd>{{ $asset->currentEmployee?->user?->name ?? 'Unassigned' }}</dd></div>@endif
        </dl>
    </x-card>

    @if ($canViewHistory)
        <p><a class="ui-btn ui-btn-secondary" href="{{ route('assets.lifecycle', $asset) }}">View lifecycle timeline</a></p>
        <x-card title="Asset history" description="Status and condition changes recorded for this asset.">
            @if ($asset->statusHistories->isNotEmpty())
                <ul class="ui-feed">
                    @foreach ($asset->statusHistories as $history)
                        <li>
                            <span class="ui-feed-dot" aria-hidden="true"></span>
                            <div>
                                <span class="ui-cell-main">{{ ucwords(str_replace('_', ' ', $history->new_status)) }} · {{ ucfirst(str_replace('_', ' ', $history->new_condition)) }}</span>
                                <span class="ui-cell-sub">{{ ucfirst(str_replace('_', ' ', $history->old_status)) }} / {{ ucfirst(str_replace('_', ' ', $history->old_condition)) }} → {{ ucfirst(str_replace('_', ' ', $history->new_status)) }} / {{ ucfirst(str_replace('_', ' ', $history->new_condition)) }}</span>
                                @if ($history->remarks)<span class="ui-cell-sub">{{ $history->remarks }}</span>@endif
                            </div>
                            <time>{{ $history->changed_at?->format('M j, Y') }}</time>
                        </li>
                    @endforeach
                </ul>
            @elseif ($asset->activities->isNotEmpty())
                <ul class="ui-feed">
                    @foreach ($asset->activities as $activity)
                        <li>
                            <span class="ui-feed-dot" aria-hidden="true"></span>
                            <div><span class="ui-cell-main">{{ ucfirst(str_replace('_', ' ', $activity->action_type)) }}</span><span class="ui-cell-sub">{{ \App\Support\ActivityText::description($activity->description, $activity->details) ?: 'Asset activity recorded.' }}</span></div>
                            <time>{{ $activity->occurred_at?->format('M j, Y') }}</time>
                        </li>
                    @endforeach
                </ul>
            @else
                <x-empty-state title="No asset history is available." message="New asset activity will appear here when recorded." icon="history" />
            @endif
        </x-card>
    @endif
@endsection
