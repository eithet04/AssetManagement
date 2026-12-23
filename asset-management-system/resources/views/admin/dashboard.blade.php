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

    $distribution = [
        ['Available', $availableAssets, 'is-success'],
        ['Assigned', $assignedAssets, 'is-info'],
        ['Under maintenance', $maintenanceAssets, 'is-warning'],
        ['Damaged', $damagedAssets, 'is-danger'],
        ['Disposed', $disposedAssets, 'is-neutral'],
    ];
@endphp

<x-layouts.app title="Dashboard" section="Workspace">
    <div class="ui-page">
        <header class="dash-hero">
            <div class="dash-hero-main">
                <span class="dash-eyebrow">
                    <span class="dash-live-dot" aria-hidden="true"></span>
                    {{ now()->format('D, M j, Y') }} · {{ auth()->user()->role?->name ?? 'Workspace' }}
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

        <div class="dash-grid">
            <x-card title="Recent activities">
                <x-slot:actions>
                    <a class="dash-link-more" href="{{ route('operations.history') }}">View all history <x-icon name="arrow-right" /></a>
                </x-slot:actions>
                <x-activity-feed :activities="$recentActivities" />
            </x-card>

            <div class="dash-stack">
                <section class="dash-panel" aria-label="Asset distribution">
                    <div class="dash-panel-head">
                        <h2 class="dash-panel-title">Asset distribution</h2>
                        <span class="dash-panel-meta">{{ number_format($totalAssets) }} total</span>
                    </div>

                    <div class="dash-dist-bar" role="img" aria-label="Asset breakdown bar">
                        @foreach ($distribution as [$dLabel, $dCount, $dClass])
                            @if ($dCount > 0)
                                <span class="dash-dist-seg {{ $dClass }}" style="width: {{ max(2, round(($dCount / $safeTotal) * 100, 2)) }}%" title="{{ $dLabel }}: {{ number_format($dCount) }}"></span>
                            @endif
                        @endforeach
                    </div>

                    <ul class="dash-dist-list">
                        @foreach ($distribution as [$dLabel, $dCount, $dClass])
                            <li>
                                <span class="dash-dot {{ $dClass }}" aria-hidden="true"></span>
                                <span class="dash-dist-name">{{ $dLabel }}</span>
                                <strong class="dash-dist-val">{{ number_format($dCount) }}</strong>
                                <span class="dash-dist-pct">{{ $pct($dCount) }}%</span>
                            </li>
                        @endforeach
                    </ul>
                </section>

                <section class="dash-panel" aria-label="Quick actions">
                    <div class="dash-panel-head">
                        <h2 class="dash-panel-title">Quick links</h2>
                    </div>
                    <div class="dash-quick-list">
                        <a class="dash-quick-item" href="{{ route('operations.purchases.create') }}">
                            <span class="dash-quick-icon ui-tone-primary" aria-hidden="true"><x-icon name="purchases" /></span>
                            <span class="dash-quick-label">Record purchase</span>
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                        <a class="dash-quick-item" href="{{ route('operations.consumables.index') }}">
                            <span class="dash-quick-icon ui-tone-info" aria-hidden="true"><x-icon name="categories" /></span>
                            <span class="dash-quick-label">Consumable inventory</span>
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                        <a class="dash-quick-item" href="{{ route('operations.reports') }}">
                            <span class="dash-quick-icon ui-tone-success" aria-hidden="true"><x-icon name="reports" /></span>
                            <span class="dash-quick-label">Asset reports</span>
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                    </div>
                </section>
            </div>
        </div>
    </div>
</x-layouts.app>
