{{-- Asset requests: a tab on the Asset operations page (Phase 11). --}}
<div class="ops-tab-panel" id="requests" data-tab-panel role="tabpanel" aria-labelledby="tab-requests">
@php
    $requestRoles = ['employee' => 'Employee', 'manager' => 'Manager'];
    $requestStatuses = ['pending' => 'Pending', 'approved' => 'Approved', 'fulfilled' => 'Fulfilled', 'cancelled' => 'Cancelled'];
    $hasRequestFilters = collect($requestFilters ?? [])->filter(fn ($v) => filled($v))->isNotEmpty();
@endphp
<x-table caption="Asset request management" class="ops-table">
    <x-slot:toolbar>
        <form class="ui-filters ops-filters" method="GET" action="{{ route('operations.requests') }}" data-filters>
            <div class="ops-filter-grid ops-filter-grid-5">
                <x-form.field name="q" label="Requester" type="search" :value="$requestFilters['q'] ?? ''" placeholder="Name or ID" id="requester-search" />
                <x-form.field name="department_id" label="Department" type="select" :options="$requestDepartments" placeholder="All departments" :value="$requestFilters['department_id'] ?? ''" id="request-department" />
                <x-form.field name="requester_role" label="Role permission" type="select" :options="$requestRoles" placeholder="All roles" :value="$requestFilters['requester_role'] ?? ''" id="request-role" />
                <x-form.field name="request_category_id" label="Item" type="select" :options="$requestCategories" placeholder="All items" :value="$requestFilters['request_category_id'] ?? ''" id="request-category" />
                <x-form.field name="request_status" label="Status" type="select" :options="$requestStatuses" placeholder="All statuses" :value="$requestFilters['request_status'] ?? ''" id="request-status" />
            </div>
            <div class="ops-filter-bar-actions">
                <button class="ui-btn ui-btn-primary ui-btn-sm" type="submit">Filter</button>
                @if ($hasRequestFilters)
                    <a class="ui-btn ui-btn-ghost ui-btn-sm" href="{{ route('operations.requests') }}">Clear</a>
                @endif
            </div>
            <span class="ops-filter-count">{{ number_format($requests->total()) }} {{ \Illuminate\Support\Str::plural('request', $requests->total()) }}</span>
        </form>
    </x-slot:toolbar>

    <thead>
        <tr>
            <th>Request</th>
            <th>Requester</th>
            <th>Department</th>
            <th>Item</th>
            <th>Reason</th>
            <th>Date</th>
            <th>Status</th>
            <th class="ops-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($requests as $assetRequest)
            @php($requester = $assetRequest->requester)
            <tr>
                <td><span class="ui-code">#{{ $assetRequest->id }}</span></td>
                <td>
                    <span class="ui-cell-main">{{ $requester?->name ?? 'Former user' }}</span>
                    <span class="ui-cell-sub">{{ \Illuminate\Support\Str::headline($requester?->role?->slug ?? 'unknown') }}@if ($requester?->employee?->employee_code) · {{ $requester->employee->employee_code }}@endif</span>
                </td>
                <td>{{ $assetRequest->department?->name ?? '—' }}</td>
                <td><span class="asset-category-pill">{{ $assetRequest->category?->name ?? '—' }}</span></td>
                <td>{{ $assetRequest->business_reason }}</td>
                <td class="ops-date">{{ $assetRequest->created_at?->format('M j, Y · g:i A') }}</td>
                <td><x-badge :status="$assetRequest->status" /></td>
                <td class="ops-col-actions">
                    <div class="ops-actions">
                        <a
                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                            href="{{ route('operations.requests.show', $assetRequest) }}"
                            aria-label="View details"
                        >
                            <x-icon name="eye" />
                        </a>
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="8" title="No asset requests found." icon="requests" />
        @endforelse
    </tbody>
    <x-slot:footer>{{ $requests->links() }}</x-slot:footer>
</x-table>
</div>
