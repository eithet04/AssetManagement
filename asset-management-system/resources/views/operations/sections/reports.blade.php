@php
    $reportTypes = $role === 'manager'
        ? ['assets' => 'Department asset register', 'employee_allocation' => 'Employee allocation', 'available' => 'Available assets', 'movements' => 'Movement history', 'department_summary' => 'Department summary']
        : ['assets' => 'Asset inventory', 'current_assignments' => 'Current assignments', 'assignments' => 'Assignment history', 'available' => 'Available assets', 'status_condition' => 'Status & condition', 'disposals' => 'Disposal records', 'department' => 'By department', 'location' => 'By location', 'category' => 'By item', 'movements' => 'Activity history'];

    $activeLabel = $reportTypes[$reportType] ?? 'Report';
    $recordTotal = $reportType === 'department_summary'
        ? count($departmentSummary) - 1
        : ($reportRows ? $reportRows->total() : 0);

    $chartRows = $reportType === 'department_summary' ? collect() : $reportRows->getCollection();
    $chartTitle = match ($reportType) {
        'department_summary' => 'Department overview',
        'department', 'location', 'category' => 'Assets by '.($reportType === 'category' ? 'item' : $reportType),
        'assignments', 'current_assignments', 'employee_allocation' => 'Assignment types',
        'status_condition' => 'Status & condition',
        'disposals' => 'Disposal methods',
        'movements' => 'Activity types',
        default => 'Asset status',
    };
    $chartItems = match ($reportType) {
        'department_summary' => collect($departmentSummary)->except('department')->mapWithKeys(fn ($value, $key) => [ucfirst(str_replace('_', ' ', $key)) => (int) $value]),
        'department', 'location', 'category' => $chartRows->mapWithKeys(fn ($row) => [$row->name => (int) ($reportType === 'department' ? $row->assigned_assets_count : $row->assets_count)]),
        'assignments', 'current_assignments', 'employee_allocation' => $chartRows->countBy(fn ($row) => ucfirst($row->assignment_type ?? 'employee')),
        'status_condition' => $chartRows->mapWithKeys(fn ($row) => [str($row->status)->headline().' / '.str($row->condition)->headline() => (int) $row->asset_count]),
        'disposals' => $chartRows->countBy(fn ($row) => ucfirst($row->method ?? 'Not recorded')),
        'movements' => $chartRows->countBy(fn ($row) => ucfirst(str_replace('_', ' ', $row->action_type))),
        default => $chartRows->countBy(fn ($row) => ucfirst(str_replace('_', ' ', $row->display_status))),
    };
    $chartItems = $chartItems->sortDesc()->take(6);
    $chartMaximum = max(1, (int) $chartItems->max());
    $chartTotal = max(1, (int) $chartItems->sum());

    $isCompactReportTable = in_array($reportType, ['department', 'location', 'category', 'status_condition'], true);
    $isInventoryTable = ! in_array($reportType, ['department_summary', 'status_condition', 'disposals', 'assignments', 'current_assignments', 'employee_allocation', 'movements', 'department', 'location', 'category'], true);

    $barPalette = [
        'var(--color-primary)',
        'color-mix(in srgb, var(--color-ink) 74%, var(--color-surface))',
        'color-mix(in srgb, var(--color-primary) 68%, var(--color-surface))',
        'var(--color-muted)',
        'var(--color-subtle)',
        'var(--color-border-strong)',
    ];
    $barColorFor = function (string $label, int $index) use ($barPalette): string {
        $lower = strtolower($label);
        return match (true) {
            str_contains($lower, 'available'), str_contains($lower, 'good') => 'var(--color-primary)',
            str_contains($lower, 'assigned'), str_contains($lower, 'employee') => 'color-mix(in srgb, var(--color-ink) 78%, var(--color-surface))',
            str_contains($lower, 'maintenance'), str_contains($lower, 'fair') => 'var(--color-muted)',
            str_contains($lower, 'damaged') => 'var(--color-danger)',
            str_contains($lower, 'disposed'), str_contains($lower, 'retired') => 'var(--color-subtle)',
            default => $barPalette[$index % count($barPalette)],
        };
    };
@endphp

<div class="reports-page">
    <x-page-header :title="$pageTitle" />

    <x-flash-messages />

    <nav class="reports-tabs" aria-label="Report types">
        @foreach ($reportTypes as $type => $label)
            <a href="{{ route('operations.reports', ['type' => $type]) }}"
               class="reports-tab @if ($reportType === $type) is-active @endif"
               @if ($reportType === $type) aria-current="page" @endif>
                {{ $label }}
            </a>
        @endforeach
    </nav>

    @if ($chartItems->isNotEmpty())
        <section class="ui-card reports-breakdown" aria-labelledby="report-chart-title">
            <div class="reports-breakdown-head">
                <h2 id="report-chart-title">{{ $chartTitle }}</h2>
                <span class="reports-count-pill">{{ number_format($chartItems->sum()) }}</span>
            </div>
            <div class="reports-bars">
                @foreach ($chartItems as $label => $value)
                    @php
                        $barColor = $barColorFor($label, $loop->index);
                        $widthPct = round(($value / $chartMaximum) * 100, 1);
                        $sharePct = round(($value / $chartTotal) * 100, 1);
                    @endphp
                    <div class="reports-bar-row">
                        <span class="reports-bar-label" title="{{ $label }}">
                            <i class="reports-bar-dot" style="background: {{ $barColor }};"></i>
                            {{ $label }}
                        </span>
                        <div class="reports-bar-track" role="img" aria-label="{{ $label }}: {{ $value }}">
                            <span style="width: {{ $widthPct }}%; background: {{ $barColor }};"></span>
                        </div>
                        <span class="reports-bar-metric">
                            <strong>{{ number_format($value) }}</strong>
                            <small>{{ $sharePct }}%</small>
                        </span>
                    </div>
                @endforeach
            </div>
        </section>
    @endif

    @if ($reportType === 'department_summary')
        <div class="reports-table-head">
            <div class="reports-table-head-title">
                <h2>{{ $activeLabel }}</h2>
                <span class="reports-count-pill">{{ number_format($recordTotal) }}</span>
            </div>
            <a class="ui-btn ui-btn-primary ui-btn-sm" href="{{ route('operations.reports', ['type' => $reportType, 'download' => 'pdf']) }}" target="_blank" rel="noopener">
                <x-icon name="download" /> Export PDF
            </a>
        </div>
        <section class="ui-stat-grid" aria-label="Department asset summary">
            @foreach ($departmentSummary as $metric => $value)
                @if ($metric !== 'department')
                    <x-stat-card :label="ucfirst(str_replace('_', ' ', $metric))" :value="$value" />
                @endif
            @endforeach
        </section>
    @else
        <div @class(['reports-table-head', 'is-compact-table' => $isCompactReportTable])>
            <div class="reports-table-head-title">
                <h2>{{ $activeLabel }}</h2>
                <span class="reports-count-pill">{{ number_format($recordTotal) }}</span>
            </div>
            <a class="ui-btn ui-btn-primary ui-btn-sm" href="{{ route('operations.reports', ['type' => $reportType, 'download' => 'pdf']) }}" target="_blank" rel="noopener">
                <x-icon name="download" /> Export PDF
            </a>
        </div>

        <x-table :caption="$activeLabel" @class(['reports-table', 'is-compact-table' => $isCompactReportTable, 'reports-inventory-table' => $isInventoryTable])>
            @if ($reportType === 'status_condition')
                <thead>
                    <tr>
                        <th>Status</th>
                        <th>Condition</th>
                        <th class="ui-col-num">Assets</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        <tr>
                            <td><x-badge :status="$row->display_status" /></td>
                            <td><x-badge :status="$row->condition" /></td>
                            <td class="ui-col-num"><strong>{{ number_format($row->asset_count) }}</strong></td>
                        </tr>
                    @empty
                        <x-table.empty colspan="3" title="No assets found." />
                    @endforelse
                </tbody>
            @elseif ($reportType === 'disposals')
                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Reason</th>
                        <th>Method</th>
                        <th>Disposal date</th>
                        <th>Performed by</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        <tr>
                            <td>
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $row->asset_id) }}">{{ $row->asset?->name ?? '—' }}</a>
                                <span class="ui-cell-sub ui-code">{{ $row->asset?->asset_code }}</span>
                            </td>
                            <td>
                                <span class="ui-cell-main">{{ $row->reason_label }}</span>
                                @if ($row->remarks)
                                    <span class="ui-cell-sub">{{ $row->remarks }}</span>
                                @endif
                            </td>
                            <td><span class="asset-category-pill">{{ $row->method_label }}</span></td>
                            <td class="reports-date">{{ $row->disposed_at?->format('M j, Y') ?? '—' }}</td>
                            <td>{{ $row->performedBy?->name ?? $row->reviewedBy?->name ?? '—' }}</td>
                        </tr>
                    @empty
                        <x-table.empty colspan="5" title="No disposal records." />
                    @endforelse
                </tbody>
            @elseif (in_array($reportType, ['assignments', 'current_assignments', 'employee_allocation'], true))
                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Assigned to</th>
                        <th>Assigned</th>
                        <th>Status / Closed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        <tr>
                            <td>
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $row->asset_id) }}">{{ $row->asset?->name }}</a>
                                <span class="ui-cell-sub ui-code">{{ $row->asset?->asset_code }}</span>
                            </td>
                            <td>
                                <span class="ui-cell-main">{{ $row->holderLabel() }}</span>
                                <span class="ui-cell-sub">{{ ucfirst($row->assignment_type ?? 'employee') }}</span>
                                @if ($reportType === 'assignments' && $row->previousAssignment)
                                    <span class="ui-cell-sub">From {{ $row->previousAssignment->holderLabel() }}</span>
                                @endif
                            </td>
                            <td>
                                <span class="ui-cell-main reports-date">{{ $row->assigned_at?->format('M j, Y') }}</span>
                                <span class="ui-cell-sub">by {{ $row->assignedBy?->name ?? '—' }}</span>
                            </td>
                            <td>
                                @if ($row->closed_at)
                                    <span class="ui-cell-main reports-date">{{ $row->closed_at->format('M j, Y') }}</span>
                                @else
                                    <x-badge tone="primary">Active</x-badge>
                                @endif
                                @if ($reportType === 'assignments' && $row->assetReturn)
                                    <span class="ui-cell-sub">Returned {{ $row->assetReturn->returned_at?->format('M j, Y') }} · {{ $row->assetReturn->returnLocation?->name }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="4" title="No assignment records." />
                    @endforelse
                </tbody>
            @elseif ($reportType === 'movements')
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Asset</th>
                        <th>Action</th>
                        <th>Description</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        <tr>
                            <td>
                                <span class="ui-cell-main reports-date">{{ $row->occurred_at?->format('M j, Y') }}</span>
                            </td>
                            <td>
                                <span class="ui-cell-main">{{ $row->asset?->name }}</span>
                                <span class="ui-cell-sub ui-code">{{ $row->asset?->asset_code }}</span>
                            </td>
                            <td>
                                <span class="ui-cell-main">{{ ucfirst(str_replace('_', ' ', $row->action_type)) }}</span>
                                <span class="ui-cell-sub">{{ $row->user?->name ?? 'System' }}</span>
                            </td>
                            <td>
                                {{ \App\Support\ActivityText::description($row->description, $row->details) }}
                                @if ($row->previous_status || $row->new_status)
                                    <span class="ui-cell-sub">{{ $row->referenceLabel() }} · {{ $row->previous_status ?: '—' }} → {{ $row->new_status ?: '—' }}</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="4" title="No activity records found." />
                    @endforelse
                </tbody>
            @elseif (in_array($reportType, ['department', 'location', 'category'], true))
                <thead>
                    <tr>
                        <th>{{ $reportType === 'category' ? 'Item' : ucfirst($reportType) }}</th>
                        <th class="ui-col-num">{{ $reportType === 'department' ? 'Assigned assets' : 'Assets' }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        <tr>
                            <td><strong>{{ $row->name }}</strong></td>
                            <td class="ui-col-num"><strong>{{ number_format($reportType === 'department' ? $row->assigned_assets_count : $row->assets_count) }}</strong></td>
                        </tr>
                    @empty
                        <x-table.empty colspan="2" title="No group records found." />
                    @endforelse
                </tbody>
            @else
                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Item</th>
                        <th>Location</th>
                        <th>Employee</th>
                        <th>Status</th>
                        <th>Condition</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($reportRows as $row)
                        @php
                            $employeeName = $row->currentAssignment?->assignment_type === 'location'
                                ? null
                                : ($row->currentAssignment?->holderLabel() ?? $formatName($row->currentEmployee));
                        @endphp
                        <tr>
                            <td>
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $row->id) }}">{{ $row->name }}</a>
                                <span class="ui-cell-sub ui-code">{{ $row->asset_code }}</span>
                            </td>
                            <td>
                                <span class="ui-cell-main">{{ $row->category?->name ?? '—' }}</span>
                                <span class="ui-cell-sub">{{ $row->brandMaster?->name ?? $row->brand ?? '—' }}</span>
                            </td>
                            <td>{{ $row->location?->name ?? '—' }}</td>
                            <td>{{ $employeeName ?: '—' }}</td>
                            <td><x-badge :status="$row->display_status" /></td>
                            <td><x-badge :status="$row->condition" /></td>
                        </tr>
                    @empty
                        <x-table.empty colspan="6" title="No assets found." />
                    @endforelse
                </tbody>
            @endif
            <x-slot:footer>@if ($reportRows){{ $reportRows->links() }}@endif</x-slot:footer>
        </x-table>
    @endif
</div>

<style>
    .reports-page .ui-page-header { margin-bottom: 16px; }

    .reports-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 8px;
        margin-bottom: 18px;
    }
    .reports-tab {
        display: inline-flex;
        align-items: center;
        padding: 7px 14px;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface);
        color: var(--color-muted);
        font-size: 0.82rem;
        font-weight: 550;
        text-decoration: none;
        transition: border-color 140ms ease, background-color 140ms ease, color 140ms ease;
    }
    .reports-tab:hover {
        border-color: var(--color-primary);
        color: var(--color-ink);
    }
    .reports-tab.is-active {
        border-color: var(--color-primary);
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-weight: 650;
    }

    .reports-breakdown {
        width: 100%;
        max-width: 520px;
        padding: 13px 16px;
        margin-bottom: 0;
        border-radius: 14px;
    }
    .reports-breakdown-head {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 8px;
        margin-bottom: 10px;
    }
    .reports-breakdown-head h2 {
        margin: 0;
        color: var(--color-ink);
        font-size: 0.96rem;
        font-weight: 650;
        letter-spacing: -0.01em;
    }
    .reports-count-pill {
        display: inline-flex;
        align-items: center;
        padding: 2px 10px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.74rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }

    .reports-bars {
        display: grid;
        gap: 8px;
    }
    .reports-bar-row {
        display: grid;
        grid-template-columns: minmax(90px, 130px) minmax(120px, 1fr) 68px;
        align-items: center;
        gap: 10px;
    }
    .reports-bar-label {
        display: inline-flex;
        align-items: center;
        gap: 7px;
        min-width: 0;
        color: var(--color-ink);
        font-size: 0.82rem;
        font-weight: 550;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }
    .reports-bar-dot {
        width: 8px;
        height: 8px;
        border-radius: 999px;
        flex: none;
    }
    .reports-bar-track {
        height: 7px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        overflow: hidden;
    }
    .reports-bar-track > span {
        display: block;
        height: 100%;
        border-radius: 999px;
        min-width: 4px;
    }
    .reports-bar-metric {
        display: flex;
        align-items: baseline;
        justify-content: flex-end;
        gap: 5px;
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .reports-bar-metric strong {
        color: var(--color-ink);
        font-size: 0.86rem;
        font-weight: 700;
    }
    .reports-bar-metric small {
        color: var(--color-muted);
        font-size: 0.74rem;
    }

    .reports-table-head {
        display: flex;
        align-items: center;
        justify-content: space-between;
        flex-wrap: wrap;
        gap: 10px;
        margin: 2px 0 8px;
    }
    .reports-table-head-title {
        display: inline-flex;
        align-items: center;
        gap: 8px;
    }
    .reports-table-head h2 {
        margin: 0;
        color: var(--color-ink);
        font-size: 1rem;
        font-weight: 650;
        letter-spacing: -0.01em;
    }
    .reports-page .is-compact-table {
        width: 100%;
        max-width: 680px;
    }
    .reports-page .reports-table .ui-table th,
    .reports-page .reports-table .ui-table td {
        padding: 9px 12px;
    }
    .reports-inventory-table .ui-table {
        width: 100%;
        table-layout: fixed;
    }
    .reports-page .reports-inventory-table .ui-table th,
    .reports-page .reports-inventory-table .ui-table td {
        padding: 9px 10px;
    }
    .reports-inventory-table .ui-table th:nth-child(1) { width: 22%; }
    .reports-inventory-table .ui-table th:nth-child(2) { width: 14%; }
    .reports-inventory-table .ui-table th:nth-child(3) { width: 14%; }
    .reports-inventory-table .ui-table th:nth-child(4) { width: 14%; }
    .reports-inventory-table .ui-table th:nth-child(5) { width: 18%; }
    .reports-inventory-table .ui-table th:nth-child(6) { width: 18%; }
    .reports-date {
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }

    @media (max-width: 1120px) {
        .reports-inventory-table .ui-table {
            table-layout: auto;
        }
    }

    @media (max-width: 640px) {
        .reports-bar-row {
            grid-template-columns: minmax(84px, 115px) minmax(0, 1fr) 64px;
            gap: 8px;
        }
    }
</style>
