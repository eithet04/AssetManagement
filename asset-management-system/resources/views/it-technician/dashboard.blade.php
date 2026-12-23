@extends('it-technician.layout')

@section('content')
    @php
        $greeting = now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening');

        $pendingWork = (int) $maintenanceCounts->get('requested', 0);
        $workInProgress = (int) $maintenanceCounts->get('in_progress', 0);
        $awaitingReceipt = (int) $maintenanceCounts->get('awaiting_receipt', 0);
        $completedWork = (int) $maintenanceCounts->get('completed', 0);
        $activeMaint = $pendingWork + $workInProgress + $awaitingReceipt;
        $totalAssigned = $activeMaint + $completedWork;

        $statusRows = [
            ['label' => 'Waiting to start', 'count' => $pendingWork, 'color' => '#f59e0b'],
            ['label' => 'In progress', 'count' => $workInProgress, 'color' => '#335cff'],
            ['label' => 'Awaiting receipt', 'count' => $awaitingReceipt, 'color' => '#6366f1'],
            ['label' => 'Completed', 'count' => $completedWork, 'color' => '#10b981'],
        ];
    @endphp

    <header class="dash-hero">
        <div class="dash-hero-main">
            <span class="dash-eyebrow">
                <span class="dash-live-dot" aria-hidden="true"></span>
                {{ now()->format('D, M j, Y') }} · {{ $user->role?->name ?? 'Maintenance Technician' }}
            </span>
            <h1 class="dash-hero-title">Good {{ $greeting }}, {{ $user->name }}</h1>
        </div>
        <div class="dash-hero-actions">
            <a class="ui-btn ui-btn-primary" href="{{ route('operations.maintenance') }}">
                <x-icon name="maintenance" /> Maintenance tasks
            </a>
        </div>
    </header>

    <x-flash-messages />

    <section class="dash-kpi-grid" aria-label="My maintenance summary">
        <a href="{{ route('operations.maintenance') }}" class="dash-kpi ui-tone-primary is-featured">
            <div class="dash-kpi-top">
                <span class="dash-kpi-label">Active tasks</span>
                <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
            </div>
            <div class="dash-kpi-bottom">
                <strong class="dash-kpi-value">{{ number_format($activeMaint) }}</strong>
                @if ($totalAssigned > 0)
                    <span class="dash-kpi-pill">{{ number_format($totalAssigned) }} total</span>
                @endif
            </div>
        </a>

        <a href="{{ route('operations.maintenance', ['status' => 'requested']) }}" class="dash-kpi ui-tone-warning">
            <div class="dash-kpi-top">
                <span class="dash-kpi-label">Waiting to start</span>
                <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="clock" /></span>
            </div>
            <div class="dash-kpi-bottom">
                <strong class="dash-kpi-value">{{ number_format($pendingWork) }}</strong>
            </div>
        </a>

        <a href="{{ route('operations.maintenance', ['status' => 'in_progress']) }}" class="dash-kpi ui-tone-info">
            <div class="dash-kpi-top">
                <span class="dash-kpi-label">In progress</span>
                <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="status" /></span>
            </div>
            <div class="dash-kpi-bottom">
                <strong class="dash-kpi-value">{{ number_format($workInProgress) }}</strong>
                @if ($awaitingReceipt > 0)
                    <span class="dash-kpi-pill">{{ $awaitingReceipt }} returned</span>
                @endif
            </div>
        </a>

        <a href="{{ route('operations.maintenance') }}" class="dash-kpi ui-tone-success">
            <div class="dash-kpi-top">
                <span class="dash-kpi-label">Completed</span>
                <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
            </div>
            <div class="dash-kpi-bottom">
                <strong class="dash-kpi-value">{{ number_format($completedWork) }}</strong>
            </div>
        </a>
    </section>

    <section class="dash-grid dash-grid--balanced" aria-label="Maintenance overview">
        <article class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Maintenance status</h2>
                <a class="dash-link-more" href="{{ route('operations.maintenance') }}">Open tasks <x-icon name="arrow-right" /></a>
            </div>
            <div class="dash-bars">
                @foreach ($statusRows as $row)
                    @php($pct = $totalAssigned > 0 ? round(($row['count'] / $totalAssigned) * 100, 1) : 0)
                    <div class="dash-bar-row">
                        <span class="dash-bar-label">
                            <i class="dash-dot" style="background: {{ $row['color'] }};"></i>
                            {{ $row['label'] }}
                        </span>
                        <div class="dash-bar-track" role="img" aria-label="{{ $row['label'] }}: {{ $row['count'] }}">
                            <span style="width: {{ $pct }}%; background: {{ $row['color'] }};"></span>
                        </div>
                        <span class="dash-bar-metric">
                            <strong>{{ number_format($row['count']) }}</strong>
                            <small>{{ $pct }}%</small>
                        </span>
                    </div>
                @endforeach
            </div>
        </article>

        <article class="dash-panel">
            <div class="dash-panel-head">
                <h2 class="dash-panel-title">Quick links</h2>
            </div>
            <div class="dash-quick-list">
                <a href="{{ route('operations.maintenance') }}" class="dash-quick-item">
                    <span class="dash-quick-icon ui-tone-warning"><x-icon name="maintenance" /></span>
                    <span class="dash-quick-label">Maintenance tasks</span>
                    <span class="dash-quick-count">{{ number_format($activeMaint) }}</span>
                    <x-icon name="chevron-right" class="dash-quick-arrow" />
                </a>
                <a href="{{ route('employee.assets') }}" class="dash-quick-item">
                    <span class="dash-quick-icon ui-tone-primary"><x-icon name="assets" /></span>
                    <span class="dash-quick-label">My assigned assets</span>
                    <x-icon name="chevron-right" class="dash-quick-arrow" />
                </a>
                <a href="{{ route('operations.notifications') }}" class="dash-quick-item">
                    <span class="dash-quick-icon ui-tone-info"><x-icon name="notifications" /></span>
                    <span class="dash-quick-label">Notifications</span>
                    <x-icon name="chevron-right" class="dash-quick-arrow" />
                </a>
                <a href="{{ route('audit-logs') }}" class="dash-quick-item">
                    <span class="dash-quick-icon ui-tone-neutral"><x-icon name="history" /></span>
                    <span class="dash-quick-label">Audit Logs</span>
                    <x-icon name="chevron-right" class="dash-quick-arrow" />
                </a>
            </div>
        </article>
    </section>
@endsection
