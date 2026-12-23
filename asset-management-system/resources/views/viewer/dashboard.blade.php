@extends('viewer.layout')

@section('content')
    @php
        $greeting = now()->hour < 12 ? 'morning' : (now()->hour < 18 ? 'afternoon' : 'evening');
        $totalCount = (int) $statusCounts->sum();
    @endphp

    <header class="dash-hero">
        <div class="dash-hero-main">
            <span class="dash-eyebrow">
                <span class="dash-live-dot" aria-hidden="true"></span>
                {{ now()->format('D, M j, Y') }} · {{ $user->role?->name ?? 'Management / Viewer' }}
            </span>
            <h1 class="dash-hero-title">Good {{ $greeting }}, {{ $user->name }}</h1>
        </div>
        <div class="dash-hero-actions">
            <x-badge tone="info">Read-only access</x-badge>
            <a class="ui-btn ui-btn-secondary" href="{{ route('viewer.assets') }}"><x-icon name="assets" /> All assets</a>
        </div>
    </header>

    <x-flash-messages />

    @if ($canViewStatistics)
        <section class="dash-kpi-grid" aria-label="Asset statistics">
            <div class="dash-kpi ui-tone-primary is-featured">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Total assets</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="assets" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format($totalCount) }}</strong>
                    <span class="dash-kpi-pill">{{ number_format($dashboardInsights['utilizationRate'], 1) }}% used</span>
                </div>
            </div>

            <div class="dash-kpi ui-tone-success">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Available</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format((int) $statusCounts->get('available', 0)) }}</strong>
                </div>
            </div>

            <div class="dash-kpi ui-tone-info">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Assigned</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="assignments" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format((int) $statusCounts->get('assigned', 0)) }}</strong>
                </div>
            </div>

            <div class="dash-kpi ui-tone-primary">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Recorded value</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="wallet" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value" style="font-size: 1.35rem;">{{ $dashboardInsights['currency'].' '.number_format($dashboardInsights['assetValue'], 2) }}</strong>
                </div>
            </div>

            <div class="dash-kpi ui-tone-warning">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Under maintenance</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format((int) $conditionCounts->get('under_maintenance', 0)) }}</strong>
                </div>
            </div>

            <div class="dash-kpi ui-tone-danger">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Damaged condition</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="alert" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format((int) $conditionCounts->get('damaged', 0)) }}</strong>
                </div>
            </div>

            <div class="dash-kpi ui-tone-neutral">
                <div class="dash-kpi-top">
                    <span class="dash-kpi-label">Utilization rate</span>
                    <span class="dash-kpi-icon" aria-hidden="true"><x-icon name="reports" /></span>
                </div>
                <div class="dash-kpi-bottom">
                    <strong class="dash-kpi-value">{{ number_format($dashboardInsights['utilizationRate'], 1) }}%</strong>
                </div>
            </div>
        </section>

        <x-card title="Asset status breakdown">
            <x-slot:actions><a class="dash-link-more" href="{{ route('viewer.assets') }}">All assets <x-icon name="arrow-right" /></a></x-slot:actions>
            <x-status-meters :counts="$statusCounts" label="Asset count by status" />
        </x-card>

        <section class="dash-chart-grid" aria-label="Organization-wide asset analytics">
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Asset value by department</h2>
                    <span>{{ $dashboardInsights['currency'] }}</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-department-value" aria-label="Recorded asset value by department" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Distribution by item</h2>
                    <span>Active assets</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-category-distribution" aria-label="Asset counts by item" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Distribution by location</h2>
                    <span>Top locations</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-location-distribution" aria-label="Asset counts by location" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Department comparison</h2>
                    <span>By status</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-department-comparison" aria-label="Department comparison of assigned, available and other asset counts" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Asset lifecycle</h2>
                    <span>5-year planning bands</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-lifecycle" aria-label="Asset counts grouped by age against a five-year planning life" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card">
                <div class="dash-chart-head">
                    <h2>Monthly expenditure</h2>
                    <span>Last 12 months · {{ $dashboardInsights['currency'] }}</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-expenditure" aria-label="Monthly purchase expenditure over the last 12 months" role="img"></canvas></div>
            </article>
            <article class="dash-chart-card dash-chart-wide">
                <div class="dash-chart-head">
                    <h2>Maintenance cost trends</h2>
                    <span>Last 12 months · {{ $dashboardInsights['currency'] }}</span>
                </div>
                <div class="dash-chart-canvas"><canvas id="viewer-maintenance-cost" aria-label="Monthly maintenance costs over the last 12 months" role="img"></canvas></div>
            </article>
        </section>

        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js" defer></script>
        <script>
            window.addEventListener('load', () => {
                if (!window.Chart) return;
                const isDark = document.documentElement.dataset.theme === 'dark';
                const tickColor = isDark ? '#94a3b8' : '#64748b';
                const gridColor = isDark ? 'rgba(148, 163, 184, 0.12)' : 'rgba(15, 23, 42, 0.06)';
                Chart.defaults.color = tickColor;
                Chart.defaults.borderColor = gridColor;

                const dashboardCharts = {
                    departmentValue: {{ Illuminate\Support\Js::from($dashboardInsights['departmentValueChart']) }},
                    category: {{ Illuminate\Support\Js::from($dashboardInsights['categoryChart']) }},
                    location: {{ Illuminate\Support\Js::from($dashboardInsights['locationChart']) }},
                    department: {{ Illuminate\Support\Js::from($dashboardInsights['departmentChart']) }},
                    lifecycle: {{ Illuminate\Support\Js::from($dashboardInsights['lifecycleChart']) }},
                    expenditure: {{ Illuminate\Support\Js::from($dashboardInsights['expenditureChart']) }},
                    maintenance: {{ Illuminate\Support\Js::from($dashboardInsights['maintenanceChart']) }},
                };
                const currency = {{ Illuminate\Support\Js::from($dashboardInsights['currency']) }};
                const colors = ['#335cff', '#10b981', '#f59e0b', '#ef4444', '#6366f1', '#0ea5e9', '#ec4899', '#64748b'];
                const moneyAxis = () => ({ beginAtZero: true, grid: { color: gridColor }, ticks: { callback: (value) => `${currency} ${Number(value).toLocaleString()}` } });
                const moneyTooltip = (context) => `${context.dataset.label}: ${currency} ${Number(context.raw).toLocaleString()}`;
                const createChart = (id, type, labels, datasets, options = {}) => {
                    const canvas = document.getElementById(id);
                    if (canvas) new Chart(canvas, { type, data: { labels, datasets }, options: { responsive: true, maintainAspectRatio: false, ...options } });
                };

                createChart('viewer-department-value', 'bar', dashboardCharts.departmentValue.labels, [{ label: 'Recorded acquisition value', data: dashboardCharts.departmentValue.values, backgroundColor: '#335cff', borderRadius: 8 }], {
                    indexAxis: 'y', plugins: { legend: { display: false }, tooltip: { callbacks: { label: moneyTooltip } } }, scales: { x: moneyAxis(), y: { grid: { display: false } } },
                });
                createChart('viewer-category-distribution', 'doughnut', dashboardCharts.category.labels, [{ data: dashboardCharts.category.values, backgroundColor: colors, borderWidth: 0 }], {
                    cutout: '66%', plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, padding: 14 } } },
                });
                createChart('viewer-location-distribution', 'bar', dashboardCharts.location.labels, [{ label: 'Assets', data: dashboardCharts.location.values, backgroundColor: '#10b981', borderRadius: 8 }], {
                    indexAxis: 'y', plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0 } }, y: { grid: { display: false } } },
                });
                createChart('viewer-department-comparison', 'bar', dashboardCharts.department.labels, [
                    { label: 'Assigned', data: dashboardCharts.department.assigned, backgroundColor: '#335cff', borderRadius: 4 },
                    { label: 'Available', data: dashboardCharts.department.available, backgroundColor: '#10b981', borderRadius: 4 },
                    { label: 'Other statuses', data: dashboardCharts.department.other, backgroundColor: '#f59e0b', borderRadius: 4 },
                ], { indexAxis: 'y', plugins: { legend: { position: 'bottom', labels: { usePointStyle: true } } }, scales: { x: { stacked: true, beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0 } }, y: { stacked: true, grid: { display: false } } } });
                createChart('viewer-lifecycle', 'bar', dashboardCharts.lifecycle.labels, [{ label: 'Assets', data: dashboardCharts.lifecycle.values, backgroundColor: '#6366f1', borderRadius: 8 }], {
                    plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, grid: { color: gridColor }, ticks: { precision: 0 } }, x: { grid: { display: false } } },
                });
                createChart('viewer-expenditure', 'bar', dashboardCharts.expenditure.labels, [{ label: 'Purchase expenditure', data: dashboardCharts.expenditure.values, backgroundColor: '#f59e0b', borderRadius: 8 }], {
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: moneyTooltip } } }, scales: { y: moneyAxis(), x: { grid: { display: false } } },
                });
                createChart('viewer-maintenance-cost', 'line', dashboardCharts.maintenance.labels, [{ label: 'Maintenance cost', data: dashboardCharts.maintenance.values, borderColor: '#ef4444', backgroundColor: 'rgba(239, 68, 68, 0.12)', fill: true, tension: 0.35, pointRadius: 3 }], {
                    plugins: { legend: { display: false }, tooltip: { callbacks: { label: moneyTooltip } } }, scales: { y: moneyAxis(), x: { grid: { display: false } } },
                });
            });
        </script>
    @else
        <x-card>
            <x-empty-state title="Company asset information" message="Browse the asset list, or see assets by item, department and location." icon="assets">
                <a class="ui-btn ui-btn-primary ui-btn-sm" href="{{ route('viewer.assets') }}">Open the asset list</a>
            </x-empty-state>
        </x-card>
    @endif
@endsection
