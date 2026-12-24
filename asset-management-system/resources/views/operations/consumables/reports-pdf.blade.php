@php
    $reportNames = ['stock' => 'Inventory stock', 'in' => 'Stock in', 'out' => 'Given out', 'low' => 'Low stock', 'adjustment' => 'Adjustments', 'usage' => 'Consumable usage', 'value' => 'Inventory value'];
    $stockReport = in_array($report, ['stock', 'low', 'value'], true);
    $totalQuantity = $stockReport ? $rows->sum(fn ($row) => (int) $row[3]) : $rows->sum(fn ($row) => abs((int) $row[3]));
    $knownValue = $stockReport ? $rows->sum(fn ($row) => (float) ($row[9] ?? 0)) : null;
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Consumables {{ $report }} {{ now()->format('Y-m-d') }}</title>
    <style>
        body { color: #172033; font: 11px Arial, sans-serif; margin: 24px; }
        header { display: flex; justify-content: space-between; align-items: flex-start; gap: 20px; margin-bottom: 18px; }
        h1 { font-size: 22px; margin: 0 0 7px; }
        p { color: #586174; margin: 4px 0; }
        .summary { margin-bottom: 16px; font-weight: bold; }
        .print-action { background: #2254d1; border: 0; border-radius: 5px; color: #fff; cursor: pointer; padding: 10px 14px; white-space: nowrap; }
        table { border-collapse: collapse; table-layout: fixed; width: 100%; }
        th, td { border: 1px solid #d8dde6; overflow-wrap: anywhere; padding: 6px; text-align: left; vertical-align: top; }
        th { background: #f1f4f8; font-size: 10px; }
        tbody tr:nth-child(even) { background: #f8fafc; }
        .number { text-align: right; font-variant-numeric: tabular-nums; }
        @media print {
            body { margin: 0; }
            .print-action { display: none; }
            thead { display: table-header-group; }
            tr { break-inside: avoid; }
            @page { size: A3 landscape; margin: 10mm; }
        }
    </style>
</head>
<body>
    <header>
        <div>
            <h1>{{ $reportNames[$report] }} - Consumable report</h1>
            <p>Generated {{ now()->format('M j, Y') }}</p>
            @if(!$stockReport && (filled($filters['from'] ?? null) || filled($filters['to'] ?? null)))
                <p>Period: {{ $filters['from'] ?? 'Any date' }} to {{ $filters['to'] ?? 'Any date' }}</p>
            @endif
        </div>
        <button class="print-action" type="button" onclick="window.print()">Print / Save as PDF</button>
    </header>
    <p class="summary">{{ number_format($rows->count()) }} {{ $stockReport ? 'items' : 'transactions' }} &middot; {{ number_format($totalQuantity) }} {{ $stockReport ? 'units on hand' : 'units moved' }}@if($stockReport) &middot; Known value: {{ $currency }} {{ number_format($knownValue, 2) }}@endif</p>
    <table>
        <thead><tr>@foreach($headers as $header)<th>{{ $header }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach($row as $index => $value)
                        <td @class(['number' => $stockReport ? in_array($index, [3, 4, 8, 9], true) : in_array($index, [3, 4, 5, 6], true)])>
                            @if($stockReport && $index === 5){{ ['healthy' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'][$value] ?? $value }}
                            @elseif(!$stockReport && $index === 2){{ ['in' => 'Stock in', 'out' => 'Given out', 'adjustment' => 'Adjustment'][$value] ?? $value }}
                            @elseif($stockReport && in_array($index, [8, 9], true)){{ $value === null ? '-' : $currency.' '.number_format((float) $value, 2) }}
                            @else{{ $value === null || $value === '' ? '-' : $value }}@endif
                        </td>
                    @endforeach
                </tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">No records found for this report.</td></tr>
            @endforelse
        </tbody>
    </table>
    <script>window.addEventListener('load', () => window.print());</script>
</body>
</html>
