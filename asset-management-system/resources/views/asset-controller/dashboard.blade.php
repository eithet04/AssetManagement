@php
    $hour = now()->hour;
    $greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
    $safeTotal = max(1, (int) $totalAssets);
    $pct = fn (int $count): int => $totalAssets > 0 ? (int) round(($count / $safeTotal) * 100) : 0;

    $statCards = [
        ['Total assets', $totalAssets, 'All records', 'assets', 'primary', route('operations.assets'), true],
        ['Available', $availableAssets, $pct($availableAssets).'%', 'check-circle', 'success', route('operations.assets', ['status' => 'available']), false],
        ['Assigned', $assignedAssets, $pct($assignedAssets).'%', 'assignments', 'info', route('operations.assets', ['status' => 'assigned']), false],
        ['Under maintenance', $maintenanceAssets, $pct($maintenanceAssets).'%', 'maintenance', 'warning', route('operations.assets', ['condition' => 'under_maintenance']), false],
        ['Damaged condition', $damagedAssets, $pct($damagedAssets).'%', 'alert', $damagedAssets > 0 ? 'danger' : 'neutral', route('operations.assets', ['condition' => 'damaged']), false],
        ['Disposed', $disposedAssets, $pct($disposedAssets).'%', 'disposals', 'neutral', route('operations.assets', ['status' => 'disposed']), false],
    ];

    $activityTypes = ['assigned' => 'Asset assigned', 'returned' => 'Asset returned', 'transferred' => 'Asset transferred', 'disposed' => 'Asset disposed', 'status_changed' => 'Status or condition updated', 'updated' => 'Asset information updated'];
    $statusLabel = fn (?string $status) => $status ? ucfirst(str_replace('_', ' ', $status)) : '—';
@endphp

<x-layouts.app title="Dashboard" section="Asset operations">
    <div class="ui-page">
        <header class="dash-hero">
            <div class="dash-hero-main">
                <span class="dash-eyebrow">
                    <span class="dash-live-dot" aria-hidden="true"></span>
                    {{ now()->format('D, M j, Y') }} · {{ auth()->user()->role?->name ?? 'Asset Controller' }}
                </span>
                <h1 class="dash-hero-title">Good {{ $greeting }}, {{ auth()->user()->name }}</h1>
            </div>
            <div class="dash-hero-actions">
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.assets') }}"><x-icon name="assets" /> Asset register</a>
                <a class="ui-btn ui-btn-primary" href="{{ route('operations.assets.create') }}"><x-icon name="plus" /> Register asset</a>
            </div>
        </header>

        <x-flash-messages />

        <section class="dash-kpi-grid dash-kpi-grid--3" aria-label="Asset summary">
            @foreach ($statCards as [$label, $value, $share, $icon, $tone, $href, $featured])
                <a @class(['dash-kpi', 'ui-tone-'.$tone, 'is-featured' => $featured]) href="{{ $href }}">
                    <div class="dash-kpi-top">
                        <span class="dash-kpi-label">{{ $label }}</span>
                        <span class="dash-kpi-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
                    </div>
                    <div class="dash-kpi-bottom">
                        <strong class="dash-kpi-value">{{ number_format($value) }}</strong>
                        @if ($share !== null)
                            <span class="dash-kpi-pill">{{ $share }}</span>
                        @endif
                    </div>
                </a>
            @endforeach
        </section>

        <x-card title="Recent asset activities">
            <x-table caption="Recent asset activities">
                <x-slot:toolbar>
                    <form class="ui-filters" method="GET" action="{{ route('asset-controller.dashboard') }}">
                        <x-form.field name="q" label="Asset" type="search" :value="$filters['q'] ?? ''" placeholder="Code or name" id="filter-q" />
                        <x-form.field name="type" label="Activity type" type="select" :options="$activityTypes" placeholder="All activities" :value="$filters['type'] ?? ''" id="filter-type" />
                        <x-form.field name="from" label="From" type="date" :value="$filters['from'] ?? ''" id="filter-from" />
                        <x-form.field name="to" label="To" type="date" :value="$filters['to'] ?? ''" id="filter-to" />
                        <div class="ui-filters-actions">
                            <button class="ui-btn ui-btn-primary" type="submit">Filter</button>
                            <a class="ui-btn ui-btn-ghost" href="{{ route('asset-controller.dashboard') }}">Clear</a>
                        </div>
                    </form>
                </x-slot:toolbar>
                <thead><tr><th>Asset</th><th>Activity</th><th>Status change</th><th>When</th><th class="ui-col-actions"><span class="sr-only">Details</span></th></tr></thead>
                <tbody>
                    @forelse ($activities as $activity)
                        @php
                            $details = $activity->details ?? [];
                            $activityLabel = match ($activity->action_type) {
                                'status_changed' => (($details['previous_status'] ?? null) === ($details['status'] ?? null) ? 'Condition updated' : 'Status updated'),
                                default => $activityTypes[$activity->action_type] ?? 'Asset information updated',
                            };
                            $newStatus = $details['status'] ?? $details['new_status'] ?? null;
                        @endphp
                        <tr>
                            <td><span class="ui-cell-main">{{ $activity->asset?->name ?? '—' }}</span><span class="ui-cell-sub ui-code">{{ $activity->asset?->asset_code ?? '—' }}</span></td>
                            <td><span class="ui-cell-main">{{ $activityLabel }}</span><span class="ui-cell-sub">{{ $activity->user?->name ?? 'System' }}</span></td>
                            <td>@if ($newStatus || isset($details['previous_status'])){{ $statusLabel($details['previous_status'] ?? null) }} → {{ $statusLabel($newStatus) }}@else<span class="ui-muted">—</span>@endif</td>
                            <td>{{ $activity->occurred_at?->format('M j, Y H:i') }}</td>
                            <td class="ui-col-actions">
                                <button class="ui-icon-btn" type="button" data-dialog-open="activity-{{ $activity->id }}" aria-label="View details">
                                    <x-icon name="eye" />
                                </button>
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="5" title="No activities match your filters." icon="history" />
                    @endforelse
                </tbody>
                <x-slot:footer>{{ $activities->links() }}</x-slot:footer>
            </x-table>
        </x-card>

        @foreach ($activities as $activity)
            <x-dialog :id="'activity-'.$activity->id" title="Activity details" :description="($activity->asset?->asset_code ?? '').' · '.$activity->occurred_at?->format('M j, Y H:i')">
                <p>{{ \App\Support\ActivityText::description($activity->description, $activity->details) }}</p>
                @if ($activity->details)
                    <dl class="ui-details">
                        @foreach ($activity->details as $key => $value)
                            <div><dt>{{ str($key)->replace('_', ' ')->title() }}</dt><dd>{{ is_scalar($value) ? $value : json_encode($value) }}</dd></div>
                        @endforeach
                    </dl>
                @endif
            </x-dialog>
        @endforeach
    </div>
</x-layouts.app>
