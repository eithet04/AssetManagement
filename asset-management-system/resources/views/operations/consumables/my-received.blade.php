<x-layouts.app title="Consumables received">
    <div class="ui-page my-consumables-page">
        <x-page-header title="Consumables received" />

        <div class="my-cons-head">
            <h2>Given to me</h2>
            <span class="my-cons-count">{{ number_format($received->total()) }}</span>
        </div>

        <x-table caption="Consumables given to me" class="my-cons-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Item</th>
                    <th>Quantity</th>
                    <th>Purpose</th>
                    <th>Given by</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($received as $tx)
                    <tr>
                        <td class="my-cons-date">{{ $tx->occurred_at->format('M j, Y') }}</td>
                        <td><span class="ui-cell-main">{{ $tx->item?->name ?? 'Former item' }}</span></td>
                        <td><span class="my-cons-qty">{{ number_format(abs($tx->quantity_change)) }} {{ $tx->item?->unit_of_measure }}</span></td>
                        <td>{{ $tx->purpose ?: '—' }}</td>
                        <td>{{ $tx->recordedBy?->name ?? 'Former user' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" title="Nothing has been given to you yet." icon="categories" />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $received->links() }}</x-slot:footer>
        </x-table>

        @if ($locations->total() > 0)
            <div class="my-cons-head">
                <h2>Given to locations I manage</h2>
                <span class="my-cons-count">{{ number_format($locations->total()) }}</span>
            </div>

            <x-table caption="Consumables given to locations I manage" class="my-cons-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Location</th>
                        <th>Item</th>
                        <th>Quantity</th>
                        <th>Purpose</th>
                        <th>Given by</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($locations as $tx)
                        <tr>
                            <td class="my-cons-date">{{ $tx->occurred_at->format('M j, Y') }}</td>
                            <td><span class="my-cons-loc">{{ $tx->recipientLocation?->name ?? 'Former location' }}</span></td>
                            <td><span class="ui-cell-main">{{ $tx->item?->name ?? 'Former item' }}</span></td>
                            <td><span class="my-cons-qty">{{ number_format(abs($tx->quantity_change)) }} {{ $tx->item?->unit_of_measure }}</span></td>
                            <td>{{ $tx->purpose ?: '—' }}</td>
                            <td>{{ $tx->recordedBy?->name ?? 'Former user' }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <x-slot:footer>{{ $locations->links() }}</x-slot:footer>
            </x-table>
        @endif
    </div>

    <style>
        .my-consumables-page .ui-page-header { margin-bottom: 18px; }
        .my-cons-head {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 18px 0 10px;
        }
        .my-cons-head:first-of-type { margin-top: 0; }
        .my-cons-head h2 {
            margin: 0;
            font-size: 1.06rem;
            letter-spacing: -0.02em;
            color: var(--color-ink);
        }
        .my-cons-count {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.75rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .my-cons-table { border-radius: 14px; }
        .my-cons-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .my-cons-table .ui-table th,
        .my-cons-table .ui-table td { padding: 12px 14px; }
        .my-cons-date {
            font-variant-numeric: tabular-nums;
            color: var(--color-muted);
            font-size: 0.84rem;
        }
        .my-cons-qty {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.78rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .my-cons-loc {
            font-weight: 550;
            color: var(--color-ink);
        }
    </style>
</x-layouts.app>
