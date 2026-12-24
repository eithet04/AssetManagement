@extends('it-technician.layout')

@section('breadcrumb', 'Inspection records')

@section('content')
    <x-page-header title="Inspection records" description="Every inspection stays in the audit history, even when the condition didn’t change.">
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('it.reports', ['type' => 'inspections']) }}"><x-icon name="reports" /> Full inspection report</a>
            <a class="ui-btn ui-btn-primary" href="{{ route('it.assets') }}"><x-icon name="inspection" /> Inspect an asset</a>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <x-card id="inspection-records">
        <x-table caption="Recent inspection records">
            <thead><tr><th>Date</th><th>Asset</th><th>Condition</th><th>Technical notes</th></tr></thead>
            <tbody>
                @forelse ($recentInspections as $inspection)
                    <tr>
                        <td><span class="ui-cell-main">{{ $inspection->occurred_at?->format('M j, Y') }}</span><span class="ui-cell-sub">{{ $inspection->user?->name ?? '—' }}</span></td>
                        <td><a class="ui-link" href="{{ route('it.assets.show', $inspection->asset) }}">{{ $inspection->asset?->name }}</a><span class="ui-cell-sub ui-code">{{ $inspection->asset?->asset_code }}</span></td>
                        <td>{{ ucfirst($inspection->details['previous_condition'] ?? '—') }} → {{ ucfirst($inspection->details['updated_condition'] ?? '—') }}</td>
                        <td><span class="ui-clamp">{{ $inspection->details['technical_notes'] ?? '—' }}</span></td>
                    </tr>
                @empty
                    <x-table.empty colspan="4" title="No inspection records yet." message="Open an IT asset and record its first technical inspection." icon="inspection" />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $recentInspections->links() }}</x-slot:footer>
        </x-table>
    </x-card>

@endsection
