@php
    $categoryOptions = $categories->pluck('name', 'id')->all();
    $isEmployee = auth()->user()->role?->slug === \App\Models\User::ROLE_EMPLOYEE;
    $storeRoute = $isEmployee ? 'employee.requests.store' : 'operations.my-requests.store';
    $updateRoute = $isEmployee ? 'employee.requests.update' : 'operations.my-requests.update';
    $detailsRoute = $isEmployee ? 'employee.requests.show' : 'operations.requests.show';
@endphp

<div class="my-req-page">
    <x-page-header :title="$pageTitle">
        <x-slot:actions>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="new-request">
                <x-icon name="plus" /> New request
            </button>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <div class="my-req-head">
        <h2>Request history</h2>
        <span class="my-req-count">{{ number_format($requests->total()) }}</span>
    </div>

    <x-table caption="My request history" class="my-req-table">
        <thead>
            <tr>
                <th>Request</th>
                <th>Item</th>
                <th>Status</th>
                <th>Review</th>
                <th>Submitted</th>
                <th class="my-req-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($requests as $assetRequest)
                <tr>
                    <td>
                        <span class="ui-cell-main ui-code">#{{ $assetRequest->id }}</span>
                        <span class="ui-cell-sub" title="{{ $assetRequest->business_reason }}">{{ $assetRequest->business_reason }}</span>
                    </td>
                    <td><span class="asset-category-pill">{{ $assetRequest->category?->name ?? '—' }}</span></td>
                    <td>
                        <x-badge :status="$assetRequest->status" />
                        @if ($assetRequest->fulfilledAsset)
                            <span class="ui-cell-sub ui-code">{{ $assetRequest->fulfilledAsset->asset_code }}</span>
                        @endif
                    </td>
                    <td>
                        <span class="ui-cell-main">{{ $assetRequest->reviewedBy?->name ?? $assetRequest->cancelledBy?->name ?? 'Awaiting review' }}</span>
                        @if ($assetRequest->reviewed_at)
                            <span class="ui-cell-sub my-req-date">{{ $assetRequest->reviewed_at->format('d M Y') }}</span>
                        @endif
                        @if ($assetRequest->cancellation_reason)
                            <span class="ui-cell-sub">Reason: {{ $assetRequest->cancellation_reason }}</span>
                        @elseif ($assetRequest->reviewer_remarks)
                            <span class="ui-cell-sub">{{ $assetRequest->reviewer_remarks }}</span>
                        @endif
                    </td>
                    <td class="my-req-date">{{ $assetRequest->created_at?->format('d M Y') }}</td>
                    <td class="my-req-col-actions">
                        <div class="my-req-actions">
                            <a
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                href="{{ route($detailsRoute, $assetRequest) }}"
                                aria-label="View details"
                            >
                                <x-icon name="eye" />
                            </a>
                            @if ($assetRequest->status === 'pending')
                                <button
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    type="button"
                                    data-dialog-open="edit-request-{{ $assetRequest->id }}"
                                    aria-label="Edit request"
                                >
                                    <x-icon name="edit" />
                                </button>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="6" title="No asset requests yet.">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="new-request">
                        <x-icon name="plus" /> New request
                    </button>
                </x-table.empty>
            @endforelse
        </tbody>
        <x-slot:footer>{{ $requests->links() }}</x-slot:footer>
    </x-table>
</div>

<x-dialog-form id="new-request" class="asset-action-form" title="Request an asset" :action="route($storeRoute)" submit="Submit request">
    <div class="asset-action-target ui-field-full">
        <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="requests" /></span>
        <div class="asset-action-target-meta">
            <span>New asset request</span>
            <strong>{{ auth()->user()->name }}</strong>
        </div>
    </div>
    <x-form.field scope="new-request" name="category_id" label="Asset item" type="select" data-searchable :options="$categoryOptions" placeholder="Select item" :wide="true" required />
    <x-form.field scope="new-request" name="business_reason" label="Business reason" type="textarea" rows="3" minlength="10" maxlength="3500" required placeholder="Explain what you need and why" :wide="true" />
    <x-form.field scope="new-request" name="additional_remarks" label="Additional remarks" placeholder="Optional note" maxlength="1000" :wide="true" />
</x-dialog-form>

@foreach ($requests->where('status', 'pending') as $assetRequest)
    @php($scope = 'edit-request-'.$assetRequest->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit request" :action="route($updateRoute, $assetRequest)" method="PUT" submit="Save changes">
        <div class="asset-action-target ui-field-full">
            <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="edit" /></span>
            <div class="asset-action-target-meta">
                <span>Request #{{ $assetRequest->id }}</span>
                <strong>{{ $assetRequest->category?->name ?? 'Asset request' }}</strong>
            </div>
        </div>
        <x-form.field :scope="$scope" name="category_id" label="Asset item" type="select" data-searchable :options="$categoryOptions" :value="$assetRequest->category_id" :wide="true" required />
        <x-form.field :scope="$scope" name="business_reason" label="Business reason" type="textarea" rows="3" :value="$assetRequest->business_reason" minlength="10" maxlength="5000" required :wide="true" />
    </x-dialog-form>
@endforeach

<style>
    .my-req-page .ui-page-header { margin-bottom: 16px; }
    .my-req-head {
        display: flex;
        align-items: center;
        gap: 10px;
        margin: 0 0 10px;
    }
    .my-req-head h2 {
        margin: 0;
        font-size: 1.04rem;
        letter-spacing: -0.02em;
        color: var(--color-ink);
    }
    .my-req-count {
        display: inline-flex;
        align-items: center;
        padding: 2px 9px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.74rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .my-req-table { border-radius: 14px; }
    .my-req-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .my-req-table .ui-table th,
    .my-req-table .ui-table td { padding: 11px 12px; }
    .my-req-date {
        font-variant-numeric: tabular-nums;
        color: var(--color-muted);
        white-space: nowrap;
    }
    .my-req-col-actions { text-align: left !important; width: 92px; }
    .my-req-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
</style>
