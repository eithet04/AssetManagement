@php
    $user = auth()->user();
    $hour = now()->hour;
    $greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
    $isEmployee = $user->role?->slug === \App\Models\User::ROLE_EMPLOYEE;
    $assetCount = $assignedAssets->count();
    $conditionCounts = [
        ['label' => 'Good', 'count' => $assignedAssets->where('condition', 'good')->count(), 'color' => '#10b981'],
        ['label' => 'Fair', 'count' => $assignedAssets->where('condition', 'fair')->count(), 'color' => '#f59e0b'],
        ['label' => 'Damaged', 'count' => $assignedAssets->where('condition', 'damaged')->count(), 'color' => '#ef4444'],
        ['label' => 'Under maintenance', 'count' => $assignedAssets->where('condition', 'under_maintenance')->count(), 'color' => '#6366f1'],
    ];
    $openMaintenanceCount = $assignedAssets->filter(fn ($asset) => $asset->maintenanceRecords->isNotEmpty())->count();
@endphp

<x-layouts.app title="Dashboard" section="Dashboard">
    <div class="ui-page">
        <header class="dash-hero">
            <div class="dash-hero-main">
                <span class="dash-eyebrow">
                    <span class="dash-live-dot" aria-hidden="true"></span>
                    {{ now()->format('D, M j, Y') }} · {{ $user->role?->name ?? 'Employee' }}
                </span>
                <h1 class="dash-hero-title">Good {{ $greeting }}, {{ $user->name }}</h1>
            </div>
            @if ($isEmployee)
                <div class="dash-hero-actions">
                    <a class="ui-btn ui-btn-secondary" href="{{ route('employee.assets') }}"><x-icon name="assets" /> My assets</a>
                    <a class="ui-btn ui-btn-primary" href="{{ route('employee.requests') }}#new-request">
                        <x-icon name="plus" /> Request an asset
                    </a>
                </div>
            @endif
        </header>

        <x-flash-messages />

        <section class="dash-kpi-grid" aria-label="My workspace summary">
            <a href="{{ route('employee.assets') }}" class="dash-kpi ui-tone-primary is-featured">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">My assigned assets</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="assets" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format($assetCount) }}</strong>
                    @if ($openMaintenanceCount > 0)
                        <span class="dash-kpi-pill">{{ $openMaintenanceCount }} in repair</span>
                    @endif
                </div>
            </a>

            <a href="{{ route('operations.my-consumables') }}" class="dash-kpi ui-tone-info">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Consumables received</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="categories" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format($consumableHandoutCount) }}</strong>
                    <span class="dash-kpi-pill">{{ $consumableByItem->count() }} {{ \Illuminate\Support\Str::plural('item', $consumableByItem->count()) }}</span>
                </div>
            </a>

            @if ($isEmployee)
                <a href="{{ route('employee.requests') }}" class="dash-kpi ui-tone-warning">
                    <div class="dash-kpi-top">
                        <span class="dash-kpi-label">Pending requests</span>
                        <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="clock" /></span>
                    </div>
                    <div class="dash-kpi-bottom">
                        <strong class="dash-kpi-value">{{ number_format($pendingRequestCount) }}</strong>
                    </div>
                </a>

                <a href="{{ route('employee.requests') }}" class="dash-kpi ui-tone-success">
                    <div class="dash-kpi-top">
                        <span class="dash-kpi-label">Approved requests</span>
                        <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
                    </div>
                    <div class="dash-kpi-bottom">
                        <strong class="dash-kpi-value">{{ number_format($approvedRequestCount) }}</strong>
                    </div>
                </a>
            @endif
        </section>

        <section class="dash-grid dash-grid--balanced" aria-label="Workspace overview">
            <article class="dash-panel">
                <div class="dash-panel-head">
                    <h2 class="dash-panel-title">My assets by condition</h2>
                    <a class="dash-link-more" href="{{ route('employee.assets') }}">View assets <x-icon name="arrow-right" /></a>
                </div>

                @if ($assetCount > 0)
                    <div class="dash-bars">
                        @foreach ($conditionCounts as $row)
                            @php($pct = round(($row['count'] / $assetCount) * 100, 1))
                            <div class="dash-bar-row">
                                <span class="dash-bar-label">
                                    <i class="dash-dot" style="background: {{ $row['color'] }};"></i>
                                    {{ $row['label'] }}
                                </span>
                                <div class="dash-bar-track" role="img" aria-label="{{ $row['label'] }}: {{ $row['count'] }}">
                                    <span style="width: {{ $pct }}%; background: {{ $row['color'] }};"></span>
                                </div>
                                <span class="dash-bar-metric">
                                    <strong>{{ $row['count'] }}</strong>
                                    <small>{{ $pct }}%</small>
                                </span>
                            </div>
                        @endforeach
                    </div>
                @else
                    <div class="dash-empty-inline">
                        <x-icon name="assets" />
                        <span>No assets are currently assigned to your account.</span>
                    </div>
                @endif
            </article>

            <article class="dash-panel">
                <div class="dash-panel-head">
                    <h2 class="dash-panel-title">Quick links</h2>
                </div>
                <div class="dash-quick-list">
                    <a href="{{ route('employee.assets') }}" class="dash-quick-item">
                        <span class="dash-quick-icon ui-tone-primary"><x-icon name="assets" /></span>
                        <span class="dash-quick-label">My assigned assets</span>
                        <span class="dash-quick-count">{{ number_format($assetCount) }}</span>
                        <x-icon name="chevron-right" class="dash-quick-arrow" />
                    </a>
                    <a href="{{ route('operations.my-consumables') }}" class="dash-quick-item">
                        <span class="dash-quick-icon ui-tone-info"><x-icon name="categories" /></span>
                        <span class="dash-quick-label">Consumables received</span>
                        <span class="dash-quick-count">{{ number_format($consumableHandoutCount) }}</span>
                        <x-icon name="chevron-right" class="dash-quick-arrow" />
                    </a>
                    @if ($isEmployee)
                        <a href="{{ route('employee.requests') }}" class="dash-quick-item">
                            <span class="dash-quick-icon ui-tone-warning"><x-icon name="requests" /></span>
                            <span class="dash-quick-label">My requests</span>
                            <span class="dash-quick-count">{{ number_format($pendingRequestCount + $approvedRequestCount) }}</span>
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                        <a href="{{ route('operations.my-maintenance') }}" class="dash-quick-item">
                            <span class="dash-quick-icon ui-tone-danger"><x-icon name="maintenance" /></span>
                            <span class="dash-quick-label">My maintenance</span>
                            <span class="dash-quick-count">{{ number_format($openMaintenanceCount) }}</span>
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                        <a href="{{ route('employee.notifications') }}" class="dash-quick-item">
                            <span class="dash-quick-icon ui-tone-neutral"><x-icon name="notifications" /></span>
                            <span class="dash-quick-label">Notifications</span>
                            @if ($unreadNotificationCount > 0)
                                <span class="dash-quick-count is-alert">{{ number_format($unreadNotificationCount) }}</span>
                            @endif
                            <x-icon name="chevron-right" class="dash-quick-arrow" />
                        </a>
                    @endif
                </div>
            </article>
        </section>
    </div>
</x-layouts.app>
