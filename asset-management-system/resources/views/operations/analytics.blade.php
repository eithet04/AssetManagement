@php
    $availPct = $totalAssets > 0 ? number_format(($availableAssets / $totalAssets) * 100, 1).'%' : '0%';
    $assignPct = $totalAssets > 0 ? number_format(($assignedAssets / $totalAssets) * 100, 1).'%' : '0%';
@endphp

<x-layouts.app title="Reports" section="Reports">
    <x-slot:head>
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.8/dist/chart.umd.min.js" defer></script>
    </x-slot:head>

    <div class="ui-page analytics-page">
        <x-page-header title="Reports">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.reports') }}">
                    <x-icon name="file-text" /> Report records
                </a>
            </x-slot:actions>
        </x-page-header>

        <section class="ui-card analytics-toolbar" aria-label="Report filters">
            <div class="analytics-toolbar-period">
                <span class="analytics-toolbar-label">Reporting period</span>
                <strong>{{ $periodLabel }}</strong>
            </div>

            <form method="GET" action="{{ route('operations.analytics') }}" class="analytics-filters" data-report-filters>
                <label>
                    <span class="sr-only">Report period</span>
                    <select name="period" class="ui-control" data-report-period>
                        <option value="week" @selected($period === 'week')>Weekly</option>
                        <option value="month" @selected($period === 'month')>Monthly</option>
                        <option value="year" @selected($period === 'year')>Yearly</option>
                    </select>
                </label>
                @if ($period === 'year')
                    <label>
                        <span class="sr-only">Report year</span>
                        <input class="ui-control" type="number" name="year" min="2000" max="2100" value="{{ $dateInput }}" aria-label="Report year" data-report-date>
                    </label>
                @else
                    <label>
                        <span class="sr-only">Report {{ $period === 'week' ? 'week' : 'month' }}</span>
                        <input class="ui-control" type="{{ $period === 'week' ? 'date' : 'month' }}" name="date" value="{{ $dateInput }}" aria-label="Report {{ $period === 'week' ? 'week' : 'month' }}" data-report-date>
                    </label>
                @endif
                <button class="ui-btn ui-btn-primary" type="submit">Update</button>
            </form>
        </section>

        <section class="analytics-kpi-grid" aria-label="Current inventory summary">
            <article class="ui-card analytics-kpi ui-tone-primary">
                <div class="analytics-kpi-top">
                    <span>Total assets</span>
                    <span class="analytics-kpi-icon" aria-hidden="true"><x-icon name="assets" /></span>
                </div>
                <div class="analytics-kpi-bottom">
                    <strong>{{ number_format($totalAssets) }}</strong>
                </div>
            </article>
            <article class="ui-card analytics-kpi ui-tone-success">
                <div class="analytics-kpi-top">
                    <span>Available</span>
                    <span class="analytics-kpi-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
                </div>
                <div class="analytics-kpi-bottom">
                    <strong>{{ number_format($availableAssets) }}</strong>
                    <span class="analytics-kpi-pill">{{ $availPct }}</span>
                </div>
            </article>
            <article class="ui-card analytics-kpi ui-tone-info">
                <div class="analytics-kpi-top">
                    <span>Assigned</span>
                    <span class="analytics-kpi-icon" aria-hidden="true"><x-icon name="assignments" /></span>
                </div>
                <div class="analytics-kpi-bottom">
                    <strong>{{ number_format($assignedAssets) }}</strong>
                    <span class="analytics-kpi-pill">{{ $assignPct }}</span>
                </div>
            </article>
            <article class="ui-card analytics-kpi ui-tone-warning">
                <div class="analytics-kpi-top">
                    <span>Maintenance</span>
                    <span class="analytics-kpi-icon" aria-hidden="true"><x-icon name="maintenance" /></span>
                </div>
                <div class="analytics-kpi-bottom">
                    <strong>{{ number_format($maintenanceAssets) }}</strong>
                    @if ($damagedAssets > 0)
                        <span class="analytics-kpi-pill">{{ number_format($damagedAssets) }} damaged</span>
                    @endif
                </div>
            </article>
            <article class="ui-card analytics-kpi ui-tone-neutral">
                <div class="analytics-kpi-top">
                    <span>Disposed</span>
                    <span class="analytics-kpi-icon" aria-hidden="true"><x-icon name="disposals" /></span>
                </div>
                <div class="analytics-kpi-bottom">
                    <strong>{{ number_format($retiredAssets) }}</strong>
                </div>
            </article>
        </section>

        <section class="ui-card analytics-period-card" aria-label="Activity during {{ $periodLabel }}">
            <div class="analytics-card-head">
                <h2>Period activity</h2>
                <span class="analytics-chip">{{ $periodLabel }}</span>
            </div>
            <div class="analytics-activity-grid">
                <div><strong>{{ number_format($periodRequests) }}</strong><span>Requests</span></div>
                <div><strong>{{ number_format($periodMaintenance) }}</strong><span>Maintenance</span></div>
                <div><strong>{{ number_format($periodAssignments) }}</strong><span>Assignments</span></div>
                <div><strong>{{ number_format($periodReturns) }}</strong><span>Returns</span></div>
                <div><strong>{{ number_format($periodDisposals) }}</strong><span>Disposals</span></div>
            </div>
        </section>

        {{-- Overview & Trends --}}
        <div class="analytics-group-head">
            <h2>Overview &amp; trends</h2>
        </div>
        <section class="analytics-chart-grid" aria-label="Overview and movement charts">
            <article class="ui-card analytics-chart-card analytics-chart-wide">
                <div class="analytics-card-head">
                    <h3>Asset movement &amp; service trends</h3>
                    <span class="analytics-chip">{{ $periodLabel }}</span>
                </div>
                <div class="analytics-chart-canvas analytics-trend-canvas">
                    <canvas id="report-trends" aria-label="Line chart showing asset activities and requests over time" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Assets by condition</h3>
                </div>
                <div class="analytics-chart-canvas analytics-donut-canvas">
                    <canvas id="report-condition" aria-label="Doughnut chart showing assets by condition" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Assets by item</h3>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-category" aria-label="Bar chart showing assets by item" role="img"></canvas>
                </div>
            </article>
        </section>

        {{-- Distribution --}}
        <div class="analytics-group-head">
            <h2>Distribution</h2>
        </div>
        <section class="analytics-chart-grid" aria-label="Asset distribution charts">
            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Assets by brand</h3>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-brand" aria-label="Bar chart showing assets by brand" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Assigned assets by department</h3>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-department" aria-label="Bar chart showing currently assigned assets by department" role="img"></canvas>
                </div>
            </article>
        </section>

        {{-- Costs & Maintenance --}}
        <div class="analytics-group-head">
            <h2>Costs &amp; maintenance</h2>
        </div>
        <section class="analytics-chart-grid" aria-label="Asset cost and maintenance charts">
            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Asset purchase cost by year</h3>
                    <span class="analytics-chip">{{ $currency }}</span>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-purchase-cost" aria-label="Bar chart of recorded asset purchase cost by year" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Asset value by department</h3>
                    <span class="analytics-chip">{{ $currency }}</span>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-department-value" aria-label="Bar chart of recorded asset acquisition value by current department" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Maintenance expenses (12 months)</h3>
                    <span class="analytics-chip">{{ $currency }}</span>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-maintenance-expense" aria-label="Line chart of maintenance expenses by month over the last 12 months" role="img"></canvas>
                </div>
            </article>

            <article class="ui-card analytics-chart-card">
                <div class="analytics-card-head">
                    <h3>Repair cost by item</h3>
                    <span class="analytics-chip">{{ $currency }}</span>
                </div>
                <div class="analytics-chart-canvas analytics-bar-canvas">
                    <canvas id="report-repair-category" aria-label="Bar chart of repair costs by asset item over the last 12 months" role="img"></canvas>
                </div>
            </article>
        </section>
    </div>

    <style>
        .analytics-page .ui-page-header { margin-bottom: 18px; }

        .analytics-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 18px;
            flex-wrap: wrap;
            padding: 16px 20px;
            margin-bottom: 16px;
            border-radius: 14px;
        }
        .analytics-toolbar-period {
            display: grid;
            gap: 2px;
        }
        .analytics-toolbar-label {
            color: var(--color-subtle);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }
        .analytics-toolbar-period strong {
            color: var(--color-ink);
            font-size: 1.02rem;
            font-weight: 700;
        }
        .analytics-filters {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .analytics-filters label { min-width: 140px; }

        /* KPI cards */
        .analytics-kpi-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 12px;
            margin-bottom: 16px;
        }
        .analytics-kpi {
            display: grid;
            gap: 12px;
            padding: 16px 18px;
            border-radius: 14px;
        }
        .analytics-kpi-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
        }
        .analytics-kpi-top > span:first-child {
            color: var(--color-muted);
            font-size: 0.8rem;
            font-weight: 600;
        }
        .analytics-kpi-icon {
            display: grid;
            place-items: center;
            width: 32px;
            height: 32px;
            border-radius: 9px;
            color: var(--tone, var(--color-primary));
            background: var(--tone-soft, var(--color-primary-soft));
            flex: none;
        }
        .analytics-kpi-icon .icon { width: 16px; height: 16px; }
        .analytics-kpi-bottom {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px;
        }
        .analytics-kpi-bottom strong {
            color: var(--color-ink);
            font-size: 1.6rem;
            font-weight: 750;
            letter-spacing: -0.03em;
            line-height: 1;
            font-variant-numeric: tabular-nums;
        }
        .analytics-kpi-pill {
            padding: 2px 8px;
            border-radius: 999px;
            background: var(--tone-soft, var(--color-surface-muted));
            color: var(--tone, var(--color-muted));
            font-size: 0.72rem;
            font-weight: 650;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        /* Period activity */
        .analytics-period-card {
            padding: 18px 20px;
            margin-bottom: 22px;
            border-radius: 14px;
        }
        .analytics-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }
        .analytics-card-head h2,
        .analytics-card-head h3 {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.96rem;
            font-weight: 650;
            letter-spacing: -0.01em;
        }
        .analytics-chip {
            flex: none;
            padding: 3px 10px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.72rem;
            font-weight: 650;
            white-space: nowrap;
        }
        .analytics-activity-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr));
            gap: 10px;
        }
        .analytics-activity-grid > div {
            display: grid;
            gap: 3px;
            padding: 12px 14px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .analytics-activity-grid strong {
            color: var(--color-ink);
            font-size: 1.35rem;
            font-weight: 750;
            line-height: 1.15;
            font-variant-numeric: tabular-nums;
        }
        .analytics-activity-grid span {
            color: var(--color-muted);
            font-size: 0.76rem;
            font-weight: 500;
        }

        /* Section headers & chart grids */
        .analytics-group-head {
            margin: 22px 0 12px;
        }
        .analytics-group-head h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 1.08rem;
            letter-spacing: -0.02em;
        }
        .analytics-chart-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 16px;
        }
        .analytics-chart-card {
            min-width: 0;
            padding: 20px;
            border-radius: 14px;
        }
        .analytics-chart-wide {
            grid-column: 1 / -1;
        }
        .analytics-chart-canvas {
            position: relative;
            width: 100%;
        }
        .analytics-trend-canvas { height: 290px; }
        .analytics-donut-canvas { height: 250px; }
        .analytics-bar-canvas { height: 260px; }

        @media (max-width: 1120px) {
            .analytics-kpi-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
            .analytics-activity-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 760px) {
            .analytics-kpi-grid,
            .analytics-activity-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .analytics-chart-grid { grid-template-columns: 1fr; }
            .analytics-chart-wide { grid-column: auto; }
        }
    </style>

    <script>
        const reportFilters = document.querySelector('[data-report-filters]');
        const reportPeriod = document.querySelector('[data-report-period]');
        reportPeriod?.addEventListener('change', () => {
            const period = reportPeriod.value;
            const params = new URLSearchParams({ period });
            window.location.assign(`${reportFilters.action}?${params.toString()}`);
        });
        document.querySelector('[data-report-date]')?.addEventListener('change', () => reportFilters.requestSubmit());

        window.addEventListener('load', () => {
            if (window.Chart) {
                const isDark = document.documentElement.dataset.theme === 'dark';
                Chart.defaults.color = isDark ? '#94a3b8' : '#64748b';
                Chart.defaults.borderColor = isDark ? 'rgba(148, 163, 184, 0.12)' : 'rgba(15, 23, 42, 0.06)';
            }
            const reportCharts = {
                condition: {{ Illuminate\Support\Js::from($conditionChart) }},
                category: {{ Illuminate\Support\Js::from($categoryChart) }},
                brand: {{ Illuminate\Support\Js::from($brandChart) }},
                department: {{ Illuminate\Support\Js::from($departmentChart) }},
                trend: {{ Illuminate\Support\Js::from($trendChart) }},
                purchaseCost: {{ Illuminate\Support\Js::from($purchaseCostChart) }},
                departmentValue: {{ Illuminate\Support\Js::from($departmentValueChart) }},
                maintenanceExpense: {{ Illuminate\Support\Js::from($maintenanceExpenseChart) }},
                repairCategory: {{ Illuminate\Support\Js::from($repairCategoryChart) }},
            };
            const chartColors = ['#335cff', '#10b981', '#f59e0b', '#ef4444', '#6366f1', '#0ea5e9', '#ec4899', '#64748b'];
            const currency = {{ Illuminate\Support\Js::from($currency) }};
            const moneyLabel = (value) => `${currency} ${Number(value).toLocaleString()}`;
            const moneyTooltip = (context) => `${context.dataset.label}: ${moneyLabel(context.raw)}`;
            const showChart = (id, config) => {
                const canvas = document.getElementById(id);
                if (canvas && window.Chart) new Chart(canvas, config);
            };
            const doughnutOptions = {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '66%',
                plugins: {
                    legend: { position: 'bottom', labels: { usePointStyle: true, padding: 18 } },
                    tooltip: { callbacks: { label: (context) => {
                        const values = context.dataset.data;
                        const total = values.reduce((sum, value) => sum + Number(value), 0);
                        const percent = total ? (Number(context.raw) / total * 100).toFixed(1) : '0.0';
                        return `${context.label}: ${context.raw} (${percent}%)`;
                    } } },
                },
            };

            showChart('report-condition', { type: 'doughnut', data: { labels: reportCharts.condition.labels, datasets: [{ data: reportCharts.condition.values, backgroundColor: chartColors, borderWidth: 0 }] }, options: doughnutOptions });
            showChart('report-category', { type: 'bar', data: { labels: reportCharts.category.labels, datasets: [{ label: 'Assets', data: reportCharts.category.values, backgroundColor: '#5d7dea', borderRadius: 7, maxBarThickness: 32 }] }, options: { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false } } } } });
            showChart('report-brand', { type: 'bar', data: { labels: reportCharts.brand.labels, datasets: [{ label: 'Assets', data: reportCharts.brand.values, backgroundColor: '#8a70d6', borderRadius: 7, maxBarThickness: 32 }] }, options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { afterLabel: (context) => `Purchase value: ${moneyLabel(reportCharts.brand.costs[context.dataIndex] || 0)}` } } }, scales: { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } } } });
            showChart('report-department', { type: 'bar', data: { labels: reportCharts.department.labels, datasets: [{ label: 'Assigned assets', data: reportCharts.department.values, backgroundColor: '#22a882', borderRadius: 7, maxBarThickness: 32 }] }, options: { indexAxis: 'y', responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false } }, scales: { x: { beginAtZero: true, ticks: { precision: 0 } }, y: { grid: { display: false } } } } });
            showChart('report-trends', { type: 'line', data: { labels: reportCharts.trend.labels, datasets: [
                { label: 'Requests', data: reportCharts.trend.requests, borderColor: '#e2a13b', backgroundColor: '#e2a13b', tension: .35 },
                { label: 'Maintenance', data: reportCharts.trend.maintenance, borderColor: '#df6f82', backgroundColor: '#df6f82', tension: .35 },
                { label: 'Assignments', data: reportCharts.trend.assignments, borderColor: '#22a882', backgroundColor: '#22a882', tension: .35 },
                { label: 'Returns', data: reportCharts.trend.returns, borderColor: '#8a70d6', backgroundColor: '#8a70d6', tension: .35 },
                { label: 'Disposals', data: reportCharts.trend.disposals, borderColor: '#3ca8bd', backgroundColor: '#3ca8bd', tension: .35 },
            ] }, options: { responsive: true, maintainAspectRatio: false, interaction: { intersect: false, mode: 'index' }, plugins: { legend: { position: 'bottom', labels: { usePointStyle: true, padding: 18 } } }, scales: { y: { beginAtZero: true, ticks: { precision: 0 } }, x: { grid: { display: false }, ticks: { maxTicksLimit: 14 } } } } });
            const moneyAxis = () => ({ beginAtZero: true, ticks: { callback: (value) => `${currency} ${Number(value).toLocaleString()}` } });
            const moneyChartOptions = { responsive: true, maintainAspectRatio: false, plugins: { legend: { display: false }, tooltip: { callbacks: { label: moneyTooltip } } } };
            showChart('report-purchase-cost', { type: 'bar', data: { labels: reportCharts.purchaseCost.labels, datasets: [{ label: 'Purchase cost', data: reportCharts.purchaseCost.values, backgroundColor: '#5d7dea', borderRadius: 7, maxBarThickness: 36 }] }, options: { ...moneyChartOptions, scales: { y: moneyAxis(), x: { grid: { display: false } } } } });
            showChart('report-department-value', { type: 'bar', data: { labels: reportCharts.departmentValue.labels, datasets: [{ label: 'Recorded acquisition value', data: reportCharts.departmentValue.values, backgroundColor: '#22a882', borderRadius: 7, maxBarThickness: 30 }] }, options: { ...moneyChartOptions, indexAxis: 'y', scales: { x: moneyAxis(), y: { grid: { display: false } } } } });
            showChart('report-maintenance-expense', { type: 'line', data: { labels: reportCharts.maintenanceExpense.labels, datasets: [{ label: 'Maintenance expenses', data: reportCharts.maintenanceExpense.values, borderColor: '#df6f82', backgroundColor: 'rgb(223 111 130 / 16%)', fill: true, tension: .3 }] }, options: { ...moneyChartOptions, scales: { y: moneyAxis(), x: { grid: { display: false } } } } });
            showChart('report-repair-category', { type: 'bar', data: { labels: reportCharts.repairCategory.labels, datasets: [{ label: 'Repair cost', data: reportCharts.repairCategory.values, backgroundColor: '#e2a13b', borderRadius: 7, maxBarThickness: 32 }] }, options: { ...moneyChartOptions, scales: { y: moneyAxis(), x: { grid: { display: false } } } } });
        });
    </script>
</x-layouts.app>
