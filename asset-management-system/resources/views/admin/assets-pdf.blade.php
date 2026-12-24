<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Asset register — Axora</title>
    <style>
        :root {
            --ink: #0f172a;
            --ink-soft: #334155;
            --muted: #64748b;
            --subtle: #94a3b8;
            --border: #e2e8f0;
            --border-strong: #cbd5e1;
            --surface: #ffffff;
            --canvas: #f1f5f9;
            --header-bg: #f8fafc;
            --primary: #1d4ed8;
            --primary-soft: #eff6ff;
            --primary-ink: #1e40af;
        }

        * { box-sizing: border-box; }

        html, body {
            margin: 0;
            padding: 0;
            background: var(--canvas);
            color: var(--ink);
            font: 12.5px/1.45 'Instrument Sans', 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
            print-color-adjust: exact;
            -webkit-print-color-adjust: exact;
        }

        /* Screen-only toolbar */
        .pdf-toolbar {
            position: sticky;
            top: 0;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            padding: 12px 28px;
            background: rgba(255, 255, 255, 0.9);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border-bottom: 1px solid var(--border);
        }

        .pdf-toolbar-left {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .pdf-toolbar-title {
            font-size: 13.5px;
            font-weight: 600;
            color: var(--ink);
        }

        .pdf-toolbar-count {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--primary-soft);
            color: var(--primary-ink);
            font-size: 11.5px;
            font-weight: 600;
        }

        .pdf-toolbar-actions {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .btn-back {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 8px 13px;
            border: 1px solid var(--border-strong);
            border-radius: 8px;
            background: var(--surface);
            color: var(--ink-soft);
            font: inherit;
            font-size: 12.5px;
            font-weight: 500;
            text-decoration: none;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease;
        }

        .btn-back:hover {
            background: var(--header-bg);
            border-color: var(--subtle);
        }

        .print-action {
            display: inline-flex;
            align-items: center;
            gap: 7px;
            padding: 8px 16px;
            border: 0;
            border-radius: 8px;
            background: var(--primary);
            color: #ffffff;
            font: inherit;
            font-size: 12.5px;
            font-weight: 600;
            cursor: pointer;
            box-shadow: 0 1px 2px rgba(29, 78, 216, 0.25);
            transition: background 0.15s ease, transform 0.1s ease;
        }

        .print-action:hover {
            background: #1e40af;
        }

        .print-action svg,
        .btn-back svg {
            width: 15px;
            height: 15px;
            flex: none;
        }

        /* Paper sheet */
        .report-sheet {
            max-width: 1240px;
            margin: 24px auto 40px;
            padding: 28px 32px 32px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            box-shadow: 0 8px 30px rgba(15, 23, 42, 0.06);
        }

        .report-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 20px;
            padding-bottom: 20px;
            margin-bottom: 20px;
            border-bottom: 1.5px solid var(--border);
        }

        .report-brand {
            display: flex;
            align-items: center;
            gap: 12px;
        }

        .report-logo {
            display: grid;
            place-items: center;
            width: 38px;
            height: 38px;
            border-radius: 10px;
            background: linear-gradient(135deg, #2563eb 0%, #1d4ed8 100%);
            color: #ffffff;
            font-size: 17px;
            font-weight: 700;
            letter-spacing: -0.02em;
            flex: none;
        }

        .report-heading h1 {
            margin: 0;
            font-size: 20px;
            font-weight: 700;
            letter-spacing: -0.02em;
            color: var(--ink);
            line-height: 1.2;
        }

        .report-meta {
            margin: 4px 0 0;
            font-size: 12px;
            color: var(--muted);
        }

        .report-filters {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 8px;
        }

        .report-filter-chip {
            display: inline-flex;
            align-items: center;
            padding: 2px 8px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--header-bg);
            color: var(--ink-soft);
            font-size: 11px;
            font-weight: 500;
        }

        .report-kpis {
            display: flex;
            align-items: stretch;
            gap: 10px;
            flex-wrap: wrap;
        }

        .report-kpi {
            min-width: 104px;
            padding: 8px 13px;
            border: 1px solid var(--border);
            border-radius: 10px;
            background: var(--header-bg);
        }

        .report-kpi span {
            display: block;
            font-size: 10px;
            font-weight: 600;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            color: var(--muted);
        }

        .report-kpi strong {
            display: block;
            margin-top: 2px;
            font-size: 15px;
            font-weight: 700;
            color: var(--ink);
            font-variant-numeric: tabular-nums;
        }

        .report-kpi.is-accent {
            border-color: #bfdbfe;
            background: var(--primary-soft);
        }

        .report-kpi.is-accent span {
            color: var(--primary-ink);
        }

        .report-kpi.is-accent strong {
            color: var(--primary);
        }

        /* Table */
        .report-table {
            width: 100%;
            border-collapse: separate;
            border-spacing: 0;
            border: 1px solid var(--border);
            border-radius: 10px;
            overflow: hidden;
        }

        .report-table thead th {
            padding: 10px 11px;
            background: var(--header-bg);
            border-bottom: 1.5px solid var(--border-strong);
            color: var(--muted);
            font-size: 10.5px;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
            text-align: left;
            white-space: nowrap;
        }

        .report-table thead th.is-right,
        .report-table tbody td.is-right {
            text-align: right;
        }

        .report-table tbody td {
            padding: 9px 11px;
            border-bottom: 1px solid var(--border);
            color: var(--ink-soft);
            vertical-align: middle;
        }

        .report-table tbody tr:nth-child(even) td {
            background: #fafbfd;
        }

        .report-table tbody tr:last-child td {
            border-bottom: 0;
        }

        .cell-primary {
            display: block;
            font-weight: 600;
            color: var(--ink);
            line-height: 1.3;
        }

        .cell-sub {
            display: block;
            margin-top: 2px;
            font-size: 11px;
            color: var(--muted);
            line-height: 1.25;
        }

        .cell-code {
            display: inline-block;
            font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--ink);
            white-space: nowrap;
        }

        .cell-serial {
            display: block;
            margin-top: 2px;
            font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
            font-size: 10.5px;
            color: var(--muted);
            white-space: nowrap;
        }

        .cell-num {
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            font-weight: 600;
            color: var(--ink);
        }

        .cell-date {
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
            color: var(--ink-soft);
        }

        .cell-empty {
            color: var(--subtle);
        }

        /* Status & condition pills */
        .pill {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 11px;
            font-weight: 600;
            white-space: nowrap;
            line-height: 1.2;
        }

        .pill-dot {
            width: 6px;
            height: 6px;
            border-radius: 999px;
            background: currentColor;
            flex: none;
        }

        .pill-good,
        .pill-available {
            background: #ecfdf5;
            color: #047857;
        }

        .pill-assigned {
            background: #eff6ff;
            color: #1d4ed8;
        }

        .pill-fair,
        .pill-under_maintenance {
            background: #fffbeb;
            color: #b45309;
        }

        .pill-damaged {
            background: #fef2f2;
            color: #b91c1c;
        }

        .pill-disposed,
        .pill-default {
            background: #f1f5f9;
            color: #475569;
        }

        .report-empty {
            padding: 32px 16px !important;
            text-align: center;
            color: var(--muted);
            font-size: 13px;
        }

        .report-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 16px;
            padding-top: 12px;
            border-top: 1px solid var(--border);
            font-size: 11px;
            color: var(--muted);
        }

        @media print {
            @page {
                size: A4 landscape;
                margin: 10mm;
            }

            html, body {
                background: #ffffff;
                font-size: 10.5px;
            }

            .pdf-toolbar {
                display: none !important;
            }

            .report-sheet {
                max-width: none;
                margin: 0;
                padding: 0;
                border: 0;
                border-radius: 0;
                box-shadow: none;
            }

            .report-header {
                padding-bottom: 12px;
                margin-bottom: 12px;
            }

            .report-kpi {
                padding: 6px 10px;
                min-width: 88px;
            }

            .report-kpi strong {
                font-size: 13px;
            }

            .report-table {
                border-radius: 0;
            }

            .report-table thead {
                display: table-header-group;
            }

            .report-table thead th {
                padding: 7px 8px;
                font-size: 9.5px;
            }

            .report-table tbody td {
                padding: 6px 8px;
            }

            .report-table tbody tr {
                break-inside: avoid;
                page-break-inside: avoid;
            }

            .pill {
                font-size: 9.5px;
                padding: 2px 7px;
            }
        }
    </style>
</head>
<body>
    @php
        $totalCount = $assets->count();
        $totalValue = (float) $assets->sum(fn ($asset) => (float) ($asset->purchase_cost ?? 0));
        $availableCount = $assets->where('display_status', 'available')->count();
        $assignedCount = $assets->where('display_status', 'assigned')->count();
        $activeFilters = collect($filters)->filter(fn ($value) => filled($value));
    @endphp

    <div class="pdf-toolbar">
        <div class="pdf-toolbar-left">
            <span class="pdf-toolbar-title">Asset register</span>
            <span class="pdf-toolbar-count">{{ number_format($totalCount) }} {{ \Illuminate\Support\Str::plural('asset', $totalCount) }}</span>
        </div>
        <div class="pdf-toolbar-actions">
            <a class="btn-back" href="{{ route('operations.assets') }}">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m15 18-6-6 6-6"/></svg>
                Back to register
            </a>
            <button class="print-action" type="button" onclick="window.print()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 9V4h10v5M7 17H5a2 2 0 0 1-2-2v-4a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-2"/><rect x="7" y="14" width="10" height="6" rx="1"/></svg>
                Print / Save as PDF
            </button>
        </div>
    </div>

    <main class="report-sheet">
        <header class="report-header">
            <div class="report-brand">
                <div class="report-logo" aria-hidden="true">A</div>
                <div class="report-heading">
                    <h1>Asset register</h1>
                    <p class="report-meta">Generated {{ $generatedAt->format('M j, Y') }}</p>
                    @if ($activeFilters->isNotEmpty())
                        <div class="report-filters">
                            @foreach ($activeFilters as $key => $value)
                                <span class="report-filter-chip">
                                    {{ \Illuminate\Support\Str::headline(str_replace('_id', '', $key)) }}:
                                    {{ in_array($key, ['status', 'condition'], true) ? \Illuminate\Support\Str::headline($value) : $value }}
                                </span>
                            @endforeach
                        </div>
                    @endif
                </div>
            </div>

            <div class="report-kpis">
                <div class="report-kpi">
                    <span>Total assets</span>
                    <strong>{{ number_format($totalCount) }}</strong>
                </div>
                <div class="report-kpi">
                    <span>Available</span>
                    <strong>{{ number_format($availableCount) }}</strong>
                </div>
                <div class="report-kpi">
                    <span>Assigned</span>
                    <strong>{{ number_format($assignedCount) }}</strong>
                </div>
                <div class="report-kpi is-accent">
                    <span>Total value</span>
                    <strong>MMK {{ number_format($totalValue, 0) }}</strong>
                </div>
            </div>
        </header>

        <table class="report-table">
            <thead>
                <tr>
                    <th style="width: 24%;">Asset</th>
                    <th style="width: 12%;">Code / Serial</th>
                    <th style="width: 11%;">Item</th>
                    <th style="width: 13%;">Location</th>
                    <th style="width: 10%;">Purchased</th>
                    <th class="is-right" style="width: 12%;">Cost (MMK)</th>
                    <th style="width: 9%;">Condition</th>
                    <th style="width: 9%;">Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($assets as $asset)
                    @php
                        $brandModel = collect([$asset->brand, $asset->model])->filter()->implode(' · ');
                        $condClass = match ($asset->condition) {
                            'good' => 'pill-good',
                            'fair' => 'pill-fair',
                            'damaged' => 'pill-damaged',
                            default => 'pill-default',
                        };
                        $statusClass = match ($asset->display_status) {
                            'available' => 'pill-available',
                            'assigned' => 'pill-assigned',
                            'under_maintenance' => 'pill-under_maintenance',
                            'damaged' => 'pill-damaged',
                            'disposed' => 'pill-disposed',
                            default => 'pill-default',
                        };
                    @endphp
                    <tr>
                        <td>
                            <span class="cell-primary">{{ $asset->name }}</span>
                            @if ($brandModel !== '')
                                <span class="cell-sub">{{ $brandModel }}</span>
                            @endif
                        </td>
                        <td>
                            <span class="cell-code">{{ $asset->asset_code }}</span>
                            <span class="cell-serial">{{ $asset->serial_number ?: '—' }}</span>
                        </td>
                        <td>{{ $asset->category?->name ?? '—' }}</td>
                        <td>
                            @if ($asset->location?->name)
                                {{ $asset->location->name }}
                            @else
                                <span class="cell-empty">—</span>
                            @endif
                        </td>
                        <td class="cell-date">
                            @if ($asset->purchase_date)
                                {{ $asset->purchase_date->format('M j, Y') }}
                            @else
                                <span class="cell-empty">—</span>
                            @endif
                        </td>
                        <td class="is-right">
                            @if ($asset->purchase_cost !== null)
                                <span class="cell-num">{{ number_format((float) $asset->purchase_cost, 0) }}</span>
                            @else
                                <span class="cell-empty">—</span>
                            @endif
                        </td>
                        <td>
                            <span class="pill {{ $condClass }}">{{ \Illuminate\Support\Str::headline($asset->condition) }}</span>
                        </td>
                        <td>
                            <span class="pill {{ $statusClass }}"><span class="pill-dot"></span>{{ \Illuminate\Support\Str::headline($asset->display_status) }}</span>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td class="report-empty" colspan="8">No assets match these filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>

        <footer class="report-footer">
            <span>Axora Asset Management System</span>
            <span>{{ number_format($totalCount) }} records · {{ $generatedAt->format('M j, Y') }}</span>
        </footer>
    </main>
</body>
</html>
