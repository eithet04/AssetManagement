@extends('it-technician.layout')

@section('breadcrumb', 'Maintainable assets')

@section('content')
    @php
        $statusOptions = ['available' => 'Available', 'assigned' => 'Assigned', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance', 'disposed' => 'Disposed'];
    @endphp

    <x-page-header title="Maintainable assets" description="Search, filter and inspect equipment eligible for maintenance.">
        <x-slot:actions>
            <a class="ui-btn ui-btn-secondary" href="{{ route('it.reports', ['type' => 'register']) }}"><x-icon name="reports" /> Asset report</a>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <x-card id="asset-overview">
        <x-table caption="Maintainable assets">
            <x-slot:toolbar>
                @php
                    $moreActive = collect(['department', 'location', 'condition'])->filter(fn ($key) => filled($filters[$key] ?? null))->count();
                @endphp
                <x-filter-bar :action="route('it.assets')" :more-active="$moreActive" :active="collect($filters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty()" id="it-asset-filters">
                    <x-form.field name="search" label="Search" type="search" :value="$filters['search'] ?? ''" placeholder="Code, name or serial" id="filter-search" />
                    <x-form.field name="category" label="Item" type="select" :options="$categories->pluck('name', 'id')->all()" placeholder="All items" :value="$filters['category'] ?? ''" id="filter-category" />
                    <x-form.field name="status" label="Status" type="select" :options="$statusOptions" placeholder="All statuses" :value="$filters['status'] ?? ''" id="filter-status" />
                    <x-slot:more>
                        <x-form.field name="department" label="Department" type="select" :options="$departments->pluck('name', 'id')->all()" placeholder="All departments" :value="$filters['department'] ?? ''" id="filter-department" />
                        <x-form.field name="location" label="Location" type="select" :options="$locations->pluck('name', 'id')->all()" placeholder="All locations" :value="$filters['location'] ?? ''" id="filter-location" />
                        <x-form.field name="condition" label="Condition" type="select" :options="['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance']" placeholder="All conditions" :value="$filters['condition'] ?? ''" id="filter-condition" />
                    </x-slot:more>
                </x-filter-bar>
            </x-slot:toolbar>
            <thead><tr><th>Asset</th><th>Item</th><th>Holder</th><th>Location</th><th>Status</th><th class="ui-col-actions"><span class="sr-only">Actions</span></th></tr></thead>
            <tbody>
                @forelse ($assets as $asset)
                    @php($department = $asset->currentEmployee?->department?->name ?? $asset->currentAssignment?->department?->name)
                    <tr>
                        <td><x-asset-cell :asset="$asset" :sub="$asset->asset_code.($asset->can_view_sensitive_details && $asset->serial_number ? ' · '.$asset->serial_number : '')" /></td>
                        <td>{{ $asset->category?->name ?? '—' }}</td>
                        <td><span class="ui-cell-main">{{ $asset->currentAssignment?->assignment_type === 'location' ? ($asset->currentAssignment->location?->name ?? '—') : ($asset->can_view_current_holder && $asset->currentEmployee ? trim($asset->currentEmployee->first_name.' '.$asset->currentEmployee->last_name) : '—') }}</span>@if ($department)<span class="ui-cell-sub">{{ $department }}</span>@endif</td>
                        <td>{{ $asset->location?->name ?? '—' }}</td>
                        <td><x-badge :status="$asset->display_status" /><span class="ui-cell-sub">Condition: {{ ucfirst(str_replace('_', ' ', $asset->condition)) }}</span></td>
                        <td class="ui-col-actions"><a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('it.assets.show', $asset) }}">Inspect</a></td>
                    </tr>
                @empty
                    <x-table.empty colspan="6" title="No maintainable assets match these filters." message="Try a different search or clear one or more filters." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $assets->links() }}</x-slot:footer>
        </x-table>
    </x-card>

@endsection
