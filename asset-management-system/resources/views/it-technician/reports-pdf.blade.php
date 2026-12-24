<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }}</title>
    <style>
        body { color: #172033; font: 12px Arial, sans-serif; margin: 24px; }
        header { align-items: flex-start; display: flex; justify-content: space-between; margin-bottom: 20px; }
        h1 { font-size: 22px; margin: 0 0 6px; }
        p { color: #586174; margin: 3px 0; }
        button { background: #172033; border: 0; border-radius: 5px; color: white; cursor: pointer; padding: 10px 14px; }
        table { border-collapse: collapse; width: 100%; }
        th, td { border: 1px solid #d8dde6; padding: 7px; text-align: left; vertical-align: top; }
        th { background: #f1f4f8; }
        @media print {
            body { margin: 10mm; }
            .print-action { display: none; }
            thead { display: table-header-group; }
            tr { break-inside: avoid; }
            @page { size: landscape; margin: 10mm; }
        }
    </style>
</head>
<body>
    <header>
        <div>
            <h1>{{ $title }}</h1>
            <p>{{ $rows->count() }} rows · Generated {{ $generatedAt->format('M j, Y') }}</p>
            @if (collect($filters)->except('type')->filter(fn ($value) => filled($value))->isNotEmpty())
                <p>Filters: {{ collect($filters)->except('type')->filter(fn ($value) => filled($value))->map(fn ($value, $key) => \Illuminate\Support\Str::headline($key).': '.$value)->implode(' · ') }}</p>
            @endif
        </div>
        <button class="print-action" type="button" onclick="window.print()">Print / Save as PDF</button>
    </header>
    <table>
        <thead><tr>@foreach ($headers as $header)<th>{{ $header }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($rows as $row)
                <tr>@foreach ($row as $value)<td>{{ $value ?? '—' }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($headers) }}">No report rows found.</td></tr>
            @endforelse
        </tbody>
    </table>
</body>
</html>
