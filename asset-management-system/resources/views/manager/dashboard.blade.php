@php
    $hour = now()->hour;
    $greeting = $hour < 12 ? 'morning' : ($hour < 18 ? 'afternoon' : 'evening');
    $totalAssets = (int) $statusCounts->sum();
    $availableAssets = (int) ($statusCounts['available'] ?? 0);
    $assignedAssets = (int) ($statusCounts['assigned'] ?? 0);
    $safeTotal = max(1, $totalAssets);
    $pct = fn (int $count): int => $totalAssets > 0 ? (int) round(($count / $safeTotal) * 100) : 0;

    $kpiCards = [
        ['Total assets', $totalAssets, null, 'assets', 'primary', route('operations.status')],
        ['Available', $availableAssets, $pct($availableAssets).'%', 'check-circle', 'success', route('operations.status', ['status' => 'available'])],
        ['Assigned', $assignedAssets, $pct($assignedAssets).'%', 'assignments', 'info', route('operations.status', ['status' => 'assigned'])],
        ['Pending requests', (int) $pendingRequestCount, null, 'requests', 'warning', route('operations.my-requests')],
    ];
@endphp

<x-layouts.app title="Dashboard" section="Workspace">
    <div class="ui-page manager-dash-page">
        <x-page-header :title="'Good '.$greeting.', '.auth()->user()->name">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.reports') }}"><x-icon name="reports" /> Reports</a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="manager-kpi-grid" aria-label="Overview">
            @foreach ($kpiCards as [$label, $value, $badge, $icon, $tone, $href])
                <a class="ui-card manager-kpi-card ui-tone-{{ $tone }}" href="{{ $href }}">
                    <div class="manager-kpi-top">
                        <span class="manager-kpi-label">{{ $label }}</span>
                        <span class="manager-kpi-icon" aria-hidden="true"><x-icon :name="$icon" /></span>
                    </div>
                    <div class="manager-kpi-bottom">
                        <strong class="manager-kpi-value">{{ number_format($value) }}</strong>
                        @if ($badge !== null)
                            <span class="manager-kpi-badge">{{ $badge }}</span>
                        @endif
                    </div>
                </a>
            @endforeach
        </section>

        <div class="manager-dash-grid">
            <x-card title="Recent activities">
                <x-slot:actions>
                    <a class="ui-link manager-dash-more" href="{{ route('operations.history') }}">View all history <x-icon name="arrow-right" /></a>
                </x-slot:actions>
                <x-activity-feed :activities="$recentActivities" />
            </x-card>

            <div class="manager-dash-side">
                <x-card title="Assets by status">
                    <x-slot:actions>
                        <a class="ui-link" href="{{ route('operations.status') }}">Status &amp; condition</a>
                    </x-slot:actions>
                    <x-status-meters :counts="$statusCounts" />
                </x-card>

                <x-card title="Pending requests">
                    <x-slot:actions>
                        <a class="ui-link" href="{{ route('operations.my-requests') }}">View my requests</a>
                    </x-slot:actions>
                    @if ($pendingRequests->isEmpty())
                        <div class="manager-empty-inline">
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

    <style>
        .manager-dash-page .ui-page-header { margin-bottom: 20px; }

        .manager-kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 14px;
            margin-bottom: 20px;
        }
        .manager-kpi-card {
            display: grid;
            gap: 14px;
            padding: 18px 20px;
            border-radius: 14px;
            text-decoration: none;
            color: inherit;
            transition: transform 0.14s ease, border-color 0.14s ease, box-shadow 0.14s ease;
        }
        .manager-kpi-card:hover {
            transform: translateY(-2px);
            border-color: color-mix(in srgb, var(--tone, var(--color-primary)) 40%, var(--color-border));
            box-shadow: var(--shadow-md);
        }
        .manager-kpi-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .manager-kpi-label {
            color: var(--color-muted);
            font-size: 0.84rem;
            font-weight: 600;
        }
        .manager-kpi-icon {
            display: grid;
            place-items: center;
            width: 34px;
            height: 34px;
            border-radius: 10px;
            color: var(--tone, var(--color-primary));
            background: var(--tone-soft, var(--color-primary-soft));
            flex: none;
        }
        .manager-kpi-icon .icon { width: 17px; height: 17px; }
        .manager-kpi-bottom {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 10px;
        }
        .manager-kpi-value {
            color: var(--color-ink);
            font-size: 1.75rem;
            font-weight: 750;
            letter-spacing: -0.03em;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }
        .manager-kpi-badge {
            padding: 2px 8px;
            border-radius: 999px;
            background: var(--tone-soft, var(--color-surface-muted));
            color: var(--tone, var(--color-muted));
            font-size: 0.72rem;
            font-weight: 650;
            font-variant-numeric: tabular-nums;
        }

        .manager-dash-grid {
            display: grid;
            grid-template-columns: minmax(0, 1.35fr) minmax(300px, 1fr);
            gap: 18px;
            align-items: start;
        }
        .manager-dash-side {
            display: grid;
            gap: 16px;
        }
        .manager-dash-more {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.84rem;
            font-weight: 600;
        }
        .manager-dash-more .icon { width: 14px; height: 14px; }
        .manager-empty-inline {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 14px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-size: 0.86rem;
            font-weight: 500;
        }
        .manager-empty-inline .icon {
            width: 17px;
            height: 17px;
            color: #047857;
            flex: none;
        }

        @media (max-width: 1080px) {
            .manager-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .manager-dash-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 560px) {
            .manager-kpi-grid { grid-template-columns: 1fr; }
        }
    </style>
</x-layouts.app>
