@php
    $hour = now()->hour;
    $greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
    $totalAssets = (int) $statusCounts->sum();
    $availableAssets = (int) ($statusCounts['available'] ?? 0);
    $assignedAssets = (int) ($statusCounts['assigned'] ?? 0);
    $safeTotal = max(1, $totalAssets);
    $pct = fn (int $count): int => $totalAssets > 0 ? (int) round(($count / $safeTotal) * 100) : 0;

    $kpiCards = [
        ['Total assets', $totalAssets, 'Department', 'assets', 'primary', route('operations.status'), true],
        ['Available', $availableAssets, $pct($availableAssets).'%', 'check-circle', 'success', route('operations.status', ['status' => 'available']), false],
        ['Assigned', $assignedAssets, $pct($assignedAssets).'%', 'assignments', 'info', route('operations.status', ['status' => 'assigned']), false],
        ['Pending requests', (int) $pendingRequestCount, $pendingRequestCount > 0 ? 'Needs review' : null, 'requests', 'warning', route('operations.my-requests'), false],
    ];
@endphp

<x-layouts.app title="Dashboard" section="Workspace">
    <div class="ui-page">
        <header class="dash-hero">
            <div class="dash-hero-main">
                <span class="dash-eyebrow">
                    <span class="dash-live-dot" aria-hidden="true"></span>
                    {{ now()->format('D, M j, Y') }} · {{ auth()->user()->role?->name ?? 'Manager' }}
                </span>
                <h1 class="dash-hero-title">Good {{ $greeting }}, {{ auth()->user()->name }}</h1>
            </div>
            <div class="dash-hero-actions">
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.status') }}"><x-icon name="status" /> Status &amp; condition</a>
                <a class="ui-btn ui-btn-primary" href="{{ route('operations.reports') }}"><x-icon name="reports" /> Reports</a>
            </div>
        </header>

        <x-flash-messages />

        <section class="dash-kpi-grid" aria-label="Overview">
            @foreach ($kpiCards as [$label, $value, $badge, $icon, $tone, $href, $featured])
                <a @class(['dash-kpi', 'ui-tone-'.$tone, 'is-featured' => $featured]) href="{{ $href }}">
                    <div class="dash-kpi-top">
                        <span class="dash-kpi-label">{{ $label }}</span>
                        <span class="dash-kpi-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
                    </div>
                    <div class="dash-kpi-bottom">
                        <strong class="dash-kpi-value">{{ number_format($value) }}</strong>
                        @if ($badge !== null)
                            <span class="dash-kpi-pill">{{ $badge }}</span>
                        @endif
                    </div>
                </a>
            @endforeach
        </section>

        <div class="dash-grid">
            <x-card title="Recent activities">
                <x-slot:actions>
                    <a class="dash-link-more" href="{{ route('operations.history') }}">View all history <x-icon name="arrow-right" /></a>
                </x-slot:actions>
                <x-activity-feed :activities="$recentActivities" />
            </x-card>

            <div class="dash-stack">
                <x-card title="Assets by status">
                    <x-slot:actions>
                        <a class="dash-link-more" href="{{ route('operations.status') }}">Status &amp; condition <x-icon name="arrow-right" /></a>
                    </x-slot:actions>
                    <x-status-meters :counts="$statusCounts" />
                </x-card>

                <x-card title="Pending requests">
                    <x-slot:actions>
                        <a class="dash-link-more" href="{{ route('operations.my-requests') }}">View requests <x-icon name="arrow-right" /></a>
                    </x-slot:actions>
                    @if ($pendingRequests->isEmpty())
                        <div class="dash-empty-inline">
                            <x-icon name="check-circle" />
                            <span>No pending requests</span>
                        </div>
                    @else
                        <ul class="ui-feed">
                            @foreach ($pendingRequests as $assetRequest)
                                <li>
                                    <span class="ui-feed-dot" aria-hidden="true"></span>
                                    <div>
                                        <span class="ui-cell-main">{{ $assetRequest->requester?->name }} · {{ $assetRequest->category?->name ?? 'Any item' }}</span>
                                        <span class="ui-cell-sub">{{ $assetRequest->business_reason }}</span>
                                    </div>
                                    <time datetime="{{ $assetRequest->created_at?->toIso8601String() }}">{{ $assetRequest->created_at?->diffForHumans() }}</time>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-card>
            </div>
        </div>
    </div>
</x-layouts.app>
