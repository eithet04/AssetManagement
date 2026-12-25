@extends('it-technician.layout')

@section('breadcrumb', 'Maintenance reports')
@section('content')
    <x-page-header title="Maintenance reports" description="Search, filter, print or export maintainable inventory and service activity.">
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('it.reports.export', request()->query()) }}" target="_blank" rel="noopener"><x-icon name="download" /> Export PDF</a>
            <button class="ui-btn ui-btn-secondary" type="button" onclick="window.print()"><x-icon name="printer" /> Print report</button>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <x-table :caption="$reportTypes[$reportType]" id="report-results">
        <x-slot:toolbar>
            <form class="ui-filters" method="GET" action="{{ route('it.reports') }}">
                <x-form.field name="type" label="Report" type="select" :options="$reportTypes" :value="$reportType" id="filter-type" />
                <x-form.field name="search" label="Search" type="search" :value="$filters['search'] ?? ''" placeholder="Code, name, serial or item" id="filter-search" />
                <x-form.field name="from" label="From" type="date" :value="$filters['from'] ?? ''" id="filter-from" />
                <x-form.field name="to" label="To" type="date" :value="$filters['to'] ?? ''" id="filter-to" />
                <div class="ui-filters-actions">
                    <button class="ui-btn ui-btn-primary" type="submit">Run report</button>
                    <a class="ui-btn ui-btn-ghost" href="{{ route('it.reports', ['type' => $reportType]) }}">Clear</a>
                </div>
            </form>
        </x-slot:toolbar>

        @if (in_array($reportType, ['department', 'location', 'condition'], true))
            <thead><tr><th>{{ $reportType === 'department' ? 'Department' : ($reportType === 'location' ? 'Location' : 'Condition') }}</th><th class="ui-col-num">Maintainable assets</th>@if ($reportType === 'department')<th class="ui-col-num">Assigned</th><th class="ui-col-num">Available</th>@endif</tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr><td>{{ $row->label }}</td><td class="ui-col-num">{{ number_format($row->total) }}</td>@if ($reportType === 'department')<td class="ui-col-num">{{ number_format($row->assigned) }}</td><td class="ui-col-num">{{ number_format($row->available) }}</td>@endif</tr>
                @empty
                    <x-table.empty :colspan="$reportType === 'department' ? 4 : 2" title="No report rows found." />
                @endforelse
            </tbody>
        @elseif ($reportType === 'inspections')
            <thead><tr><th>Date</th><th>Asset</th><th>Condition</th><th>Technical notes</th><th>Inspected by</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td>{{ $row->occurred_at?->format('M j, Y') }}</td>
                        <td><span class="ui-cell-main">{{ $row->asset?->name }}</span><span class="ui-cell-sub ui-code">{{ $row->asset?->asset_code }}</span></td>
                        <td>{{ ucfirst($row->details['previous_condition'] ?? '—') }} → {{ ucfirst($row->details['updated_condition'] ?? '—') }}</td>
                        <td>{{ $row->details['technical_notes'] ?? '—' }}</td>
                        <td>{{ $row->user?->name ?? '—' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" title="No inspection records found." />
                @endforelse
            </tbody>
        @elseif ($reportType === 'maintenance')
            <thead><tr><th>Request</th><th>Asset / problem</th><th>Technician</th><th>Status</th><th class="ui-col-num">Cost</th><th>Completed</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td><span class="ui-cell-main">#{{ $row->id }}</span><span class="ui-cell-sub">{{ $row->reported_at?->format('M j, Y') }} · {{ $row->createdBy?->name ?? '—' }}</span></td>
                        <td><span class="ui-cell-main">{{ $row->asset?->name }} <span class="ui-code">{{ $row->asset?->asset_code }}</span></span><span class="ui-cell-sub">{{ \App\Support\ActivityText::description($row->description, $row->details) }}</span></td>
                        <td>{{ $row->assignedTo?->name ?? 'Unassigned' }}</td>
                        <td><x-badge :status="$row->status" /></td>
                        <td class="ui-col-num">{{ $row->cost ?? '—' }}</td>
                        <td>{{ $row->completed_at?->format('M j, Y') ?? '—' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="6" title="No maintenance records found." />
                @endforelse
            </tbody>
        @else
            <thead><tr><th>Asset</th><th>Item</th><th>Serial number</th><th>Department</th><th>Location</th><th>Status</th></tr></thead>
            <tbody>
                @forelse ($rows as $row)
                    <tr>
                        <td><span class="ui-cell-main">{{ $row->name }}</span><span class="ui-cell-sub ui-code">{{ $row->asset_code }}</span></td>
                        <td>{{ $row->category?->name ?? '—' }}</td>
                        <td><span class="ui-code">{{ $row->serial_number ?? '—' }}</span></td>
                        <td>{{ $row->currentEmployee?->department?->name ?? $row->currentAssignment?->department?->name ?? '—' }}</td>
                        <td>{{ $row->location?->name ?? '—' }}</td>
                        <td><x-badge :status="$row->display_status" /><span class="ui-cell-sub">Condition: {{ ucfirst(str_replace('_', ' ', $row->condition)) }}</span></td>
                    </tr>
                @empty
                    <x-table.empty colspan="6" title="No maintainable assets found." />
                @endforelse
            </tbody>
        @endif

        <x-slot:footer>{{ $rows->links() }}</x-slot:footer>
    </x-table>
@endsection
