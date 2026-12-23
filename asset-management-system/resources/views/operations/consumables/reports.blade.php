<x-layouts.app title="Consumable reports">
    @php
        $reportNames = ['stock' => 'Inventory stock', 'in' => 'Stock in', 'out' => 'Given out', 'low' => 'Low stock', 'adjustment' => 'Adjustments', 'usage' => 'Consumable usage', 'value' => 'Inventory value'];
        $stockReport = in_array($report, ['stock', 'low', 'value'], true);
        $totalQuantity = $stockReport ? $rows->sum(fn ($row) => (int) $row[3]) : $rows->sum(fn ($row) => abs((int) $row[3]));
        $knownValue = $stockReport ? $rows->sum(fn ($row) => (float) ($row[9] ?? 0)) : null;
    @endphp
    <div class="ui-page consumable-report-page">
        <x-page-header title="Consumable reports">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.index') }}">
                    <x-icon name="chevron-left" /> Back to inventory
                </a>
            </x-slot:actions>
        </x-page-header>

        <form method="GET" action="{{ route('operations.consumables.reports') }}" class="ui-card consumable-report-filters">
            <div class="consumable-report-filter-heading"><div><span class="consumable-report-eyebrow">Report builder</span><h2>Choose what to review</h2></div><p>Filter activity by date or export the current report.</p></div>
            <div class="consumable-report-filter-grid">
                <label class="ui-field"><span class="ui-label">Report type</span><select class="ui-control" name="report" data-consumable-report-type>@foreach($reportNames as $key => $label)<option value="{{ $key }}" @selected($report === $key)>{{ $label }}</option>@endforeach</select></label>
                <label class="ui-field"><span class="ui-label">From date</span><input class="ui-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}" data-consumable-report-date></label>
                <label class="ui-field"><span class="ui-label">To date</span><input class="ui-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}" data-consumable-report-date></label>
                <button class="ui-btn ui-btn-primary" type="submit">View report</button>
                <button class="ui-btn ui-btn-secondary" type="submit" name="export" value="pdf">Export PDF</button>
            </div>
            <p class="consumable-report-filter-hint" data-consumable-report-hint>{{ $stockReport ? 'Stock and value reports show the current balance. Date filters apply to transaction reports.' : 'Showing recorded transactions within the selected dates.' }}</p>
        </form>

        <section class="ui-card consumable-report-result" aria-labelledby="consumable-report-title">
            <header class="consumable-report-result-head">
                <div><span class="consumable-report-eyebrow">Inventory insights</span><h2 id="consumable-report-title">{{ $reportNames[$report] }}</h2><p>{{ $stockReport ? 'Current stock and known value across the selected items.' : 'Recorded stock movements for the selected period.' }}</p></div>
                <div class="consumable-report-metrics"><div><span>{{ $stockReport ? 'Items' : 'Transactions' }}</span><strong>{{ number_format($rows->count()) }}</strong></div><div><span>{{ $stockReport ? 'Units on hand' : 'Units moved' }}</span><strong>{{ number_format($totalQuantity) }}</strong></div>@if($stockReport)<div><span>Known value</span><strong>{{ $currency }} {{ number_format($knownValue, 2) }}</strong></div>@endif</div>
            </header>
            <div class="consumable-report-scroll" role="region" aria-label="{{ $reportNames[$report] }} table" tabindex="0">
                <table class="consumable-report-table">
                    <thead><tr>@foreach($headers as $index => $header)<th scope="col" @class(['is-number' => $stockReport ? in_array($index, [3, 4, 8, 9], true) : in_array($index, [3, 4, 5, 6], true)])>{{ $header }}</th>@endforeach</tr></thead>
                    <tbody>
                        @forelse($rows as $row)
                            <tr>
                                @foreach($row as $index => $value)
                                    <td @class(['is-number' => $stockReport ? in_array($index, [3, 4, 8, 9], true) : in_array($index, [3, 4, 5, 6], true)])>
                                        @if($stockReport && $index === 0)<strong class="consumable-report-item">{{ $value }}</strong>
                                        @elseif($stockReport && $index === 5)<span @class(['consumable-report-status', 'is-healthy' => $value === 'healthy', 'is-low' => $value === 'low', 'is-out' => $value === 'out'])>{{ ['healthy' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'][$value] ?? $value }}</span>
                                        @elseif($stockReport && in_array($index, [3, 4], true))<strong>{{ number_format((int) $value) }}</strong>
                                        @elseif($stockReport && in_array($index, [8, 9], true)){{ $value === null ? '—' : $currency.' '.number_format((float) $value, 2) }}
                                        @elseif(!$stockReport && $index === 1)<strong class="consumable-report-item">{{ $value ?: '—' }}</strong>
                                        @elseif(!$stockReport && $index === 2)<span @class(['consumable-report-status', 'is-healthy' => $value === 'in', 'is-low' => $value === 'out', 'is-info' => $value === 'adjustment'])>{{ ['in' => 'Stock in', 'out' => 'Given out', 'adjustment' => 'Adjustment'][$value] ?? $value }}</span>
                                        @elseif(!$stockReport && $index === 3)<strong @class(['consumable-report-change', 'is-positive' => (int) $value > 0, 'is-negative' => (int) $value < 0])>{{ (int) $value > 0 ? '+' : '' }}{{ number_format((int) $value) }}</strong>
                                        @elseif(!$stockReport && in_array($index, [4, 5], true)){{ number_format((int) $value) }}
                                        @elseif(!$stockReport && $index === 6){{ $value === null ? '—' : $currency.' '.number_format((float) $value, 2) }}
                                        @else{{ $value === null || $value === '' ? '—' : $value }}@endif
                                    </td>
                                @endforeach
                            </tr>
                        @empty
                            <tr><td class="consumable-report-empty" colspan="{{ count($headers) }}"><strong>No records found</strong><span>Try another report type or adjust the date range.</span></td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            <footer class="consumable-report-foot"><span>{{ number_format($rows->count()) }} {{ $stockReport ? 'items' : 'transactions' }} shown</span>@if($stockReport)<span>Unknown unit costs are excluded from known value.</span>@endif</footer>
        </section>
    </div>
    <script>
        const consumableReportType = document.querySelector('[data-consumable-report-type]');
        const consumableReportDates = document.querySelectorAll('[data-consumable-report-date]');
        const consumableReportHint = document.querySelector('[data-consumable-report-hint]');
        const updateConsumableReportDates = () => {
            const currentBalance = ['stock', 'low', 'value'].includes(consumableReportType?.value);
            consumableReportDates.forEach((field) => { field.disabled = currentBalance; });
            if (consumableReportHint) consumableReportHint.textContent = currentBalance
                ? 'Stock and value reports show the current balance. Choose a transaction report to use date filters.'
                : 'Showing recorded transactions within the selected dates.';
        };
        consumableReportType?.addEventListener('change', updateConsumableReportDates);
        updateConsumableReportDates();
    </script>
    <style>
        .consumable-report-back{display:inline-block;margin:4px 0 18px;color:var(--color-primary);font-size:.85rem;font-weight:650;text-decoration:none}.consumable-report-back:hover{text-decoration:underline}
        .consumable-report-filters{padding:21px 23px;margin-bottom:22px}.consumable-report-filter-heading,.consumable-report-result-head{display:flex;align-items:flex-start;justify-content:space-between;gap:20px}.consumable-report-eyebrow{color:var(--color-primary);font-size:.7rem;font-weight:800;text-transform:uppercase;letter-spacing:.1em}.consumable-report-filter-heading h2,.consumable-report-result-head h2{margin:4px 0 6px;font-size:1.13rem;letter-spacing:-.02em}.consumable-report-filter-heading p,.consumable-report-result-head p{margin:0;color:var(--color-muted);font-size:.83rem}.consumable-report-filter-grid{display:grid;grid-template-columns:minmax(180px,1.4fr) repeat(2,minmax(140px,1fr)) auto auto;align-items:end;gap:12px;margin-top:19px}.consumable-report-filter-hint{margin:13px 0 0;color:var(--color-subtle);font-size:.78rem}.consumable-report-result{overflow:hidden}.consumable-report-result-head{align-items:center;padding:21px 24px;background:var(--color-surface-muted);border-bottom:1px solid var(--color-border)}.consumable-report-metrics{display:flex;gap:22px;flex-wrap:wrap}.consumable-report-metrics>div{display:grid;gap:3px;min-width:80px}.consumable-report-metrics span{color:var(--color-muted);font-size:.72rem}.consumable-report-metrics strong{color:var(--color-ink);font-size:.96rem;white-space:nowrap}.consumable-report-scroll{overflow:auto;max-width:100%}.consumable-report-table{width:100%;min-width:1020px;border-collapse:separate;border-spacing:0;text-align:left}.consumable-report-table th{padding:13px 16px;border-bottom:1px solid var(--color-border);background:var(--color-surface);color:var(--color-muted);font-size:.73rem;font-weight:750;letter-spacing:.025em;white-space:nowrap}.consumable-report-table td{padding:15px 16px;border-bottom:1px solid var(--color-border);color:var(--color-ink);font-size:.83rem;vertical-align:middle;white-space:nowrap}.consumable-report-table tbody tr:nth-child(even){background:var(--color-surface-muted)}.consumable-report-table tbody tr:hover{background:var(--color-primary-soft)}.consumable-report-table tbody tr:last-child td{border-bottom:0}.consumable-report-table .is-number{text-align:right;font-variant-numeric:tabular-nums}.consumable-report-item{font-weight:700}.consumable-report-status{display:inline-block;padding:5px 10px;border-radius:99px;font-size:.72rem;font-weight:750;white-space:nowrap}.consumable-report-status.is-healthy{color:var(--color-success);background:var(--color-success-soft)}.consumable-report-status.is-low{color:var(--color-warning);background:var(--color-warning-soft)}.consumable-report-status.is-out{color:var(--color-danger);background:var(--color-danger-soft)}.consumable-report-status.is-info{color:var(--color-primary);background:var(--color-primary-soft)}.consumable-report-change.is-positive{color:var(--color-success)}.consumable-report-change.is-negative{color:var(--color-warning)}.consumable-report-empty{text-align:center;padding:40px 20px!important}.consumable-report-empty strong,.consumable-report-empty span{display:block;margin:5px}.consumable-report-empty span{color:var(--color-muted)}.consumable-report-foot{display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap;padding:12px 24px;border-top:1px solid var(--color-border);color:var(--color-subtle);font-size:.75rem}
        @media(max-width:1050px){.consumable-report-filter-grid{grid-template-columns:repeat(3,minmax(0,1fr))}.consumable-report-filter-grid button{justify-self:start}.consumable-report-result-head{align-items:flex-start;flex-direction:column}}@media(max-width:650px){.consumable-report-filter-heading{display:block}.consumable-report-filter-heading p{margin-top:6px}.consumable-report-filter-grid{grid-template-columns:1fr 1fr}.consumable-report-filter-grid>.ui-field:first-child{grid-column:1/-1}.consumable-report-result-head{padding:18px}.consumable-report-metrics{gap:14px}.consumable-report-table{min-width:900px}}
    </style>
</x-layouts.app>
