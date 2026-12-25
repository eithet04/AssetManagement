@php
    $brandOptions = $brands->pluck('name', 'id')->all();
    $allSupplierOptions = $suppliers->pluck('name', 'id')->all();
    $canImport = in_array($role, ['admin', 'asset_controller'], true);
    $currencyCode = $currency ?? 'USD';
    $formatAmount = fn (float $amount) => rtrim(rtrim(number_format($amount, 2, '.', ','), '0'), '.');
    $paymentLabels = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other'];
    $activeFilterValues = collect($purchaseFilters ?? [
        'q' => request('q'),
        'supplier_id' => request('supplier_id'),
        'brand_id' => request('brand_id'),
        'inventory_type' => request('inventory_type'),
    ]);
    $hasActiveFilters = $activeFilterValues->filter(fn ($value) => filled($value))->isNotEmpty();
    $emptyTitle = $hasActiveFilters ? 'No purchase vouchers match these filters.' : 'No purchase vouchers have been recorded.';
    $emptyMessage = $hasActiveFilters ? 'Try adjusting your search or filter selections.' : 'Record a purchase voucher with one or more item lines.';
@endphp

<x-page-header :title="$pageTitle">
    <x-slot:actions>
        @if ($canImport)
            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import') }}"><x-icon name="upload" /> Import</a>
        @endif
        <a class="ui-btn ui-btn-primary" href="{{ route('operations.purchases.create') }}"><x-icon name="plus" /> Record purchase</a>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

@if ($drafts->isNotEmpty())
    <section class="ui-card purchase-drafts" aria-label="Purchase drafts">
        <div class="purchase-drafts-head">
            <div class="purchase-drafts-title">
                <span class="purchase-drafts-icon" aria-hidden="true"><x-icon name="clock" /></span>
                <h2>Your drafts</h2>
            </div>
            <x-badge tone="warning">{{ $drafts->count() }} {{ \Illuminate\Support\Str::plural('draft', $drafts->count()) }}</x-badge>
        </div>
        <div class="purchase-drafts-list">
            @foreach ($drafts as $draft)
                @php($draftLineCount = count($draft->draft_payload['items'] ?? []))
                <div class="purchase-draft-row">
                    <div class="purchase-draft-info">
                        <strong>{{ $draft->purchase_order_reference ?: 'Untitled purchase' }}</strong>
                        <small>
                            {{ $draft->supplier ?: 'Supplier not selected' }}
                            @if ($draftLineCount > 0)
                                · {{ $draftLineCount }} {{ \Illuminate\Support\Str::plural('item', $draftLineCount) }}
                            @endif
                            · Updated {{ $draft->updated_at->format('M j, Y') }}
                        </small>
                    </div>
                    <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('operations.purchases.create', ['draft' => $draft->id]) }}">
                        Continue draft <x-icon name="arrow-right" />
                    </a>
                </div>
            @endforeach
        </div>
    </section>
@endif

<x-table class="purchase-table purchase-vouchers-table" caption="Purchase vouchers">
    <x-slot:toolbar>
        <x-filter-bar :action="route('operations.purchases')" :active="$hasActiveFilters" id="purchase-filters" aria-label="Filter purchases">
            <x-form.field name="q" label="Search" :value="$purchaseFilters['q'] ?? request('q', '')" placeholder="Voucher, supplier or item" type="search" id="purchase-search-filter" />
            <x-form.field name="supplier_id" label="Supplier" type="select" :options="$allSupplierOptions" placeholder="All suppliers" :value="$purchaseFilters['supplier_id'] ?? request('supplier_id', '')" id="purchase-supplier-filter" />
            <x-form.field name="brand_id" label="Brand" type="select" :options="$brandOptions" placeholder="All brands" :value="$purchaseFilters['brand_id'] ?? request('brand_id', '')" id="purchase-brand-filter" />
            <x-form.field name="inventory_type" label="Inventory use" type="select" :options="['asset' => 'Asset registration', 'consumable' => 'Consumable stock']" placeholder="All types" :value="$purchaseFilters['inventory_type'] ?? request('inventory_type', '')" id="purchase-type-filter" />
        </x-filter-bar>
    </x-slot:toolbar>

    <thead>
        <tr>
            <th>Purchase date</th>
            <th>Voucher / reference</th>
            <th>Supplier</th>
            <th class="ui-col-num">Items</th>
            <th class="ui-col-num">Total ({{ $currencyCode }})</th>
            <th>Registration progress</th>
            <th>Invoice</th>
            <th class="ui-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($purchaseVouchers as $master)
            @php($voucherItems = $master->items)
            @php($voucherItemCount = $voucherItems->count())
            @php($voucherUnits = (int) $voucherItems->sum('quantity'))
            @php($voucherAllocated = (int) $voucherItems->sum(fn ($item) => (int) $item->registered_assets_count + $item->receivedConsumableQuantity()))
            @php($voucherRemaining = max(0, $voucherUnits - $voucherAllocated))
            @php($voucherPercent = $voucherUnits > 0 ? min(100, (int) round(($voucherAllocated / $voucherUnits) * 100)) : 0)
            @php($voucherTone = $voucherRemaining === 0 ? 'success' : ($voucherAllocated === 0 ? 'neutral' : 'warning'))
            @php($voucherStatusLabel = $voucherRemaining === 0 ? 'All registered' : ($voucherAllocated === 0 ? 'Not registered' : 'Partially registered'))
            @php($paymentLabel = $master->payment_method ? ($paymentLabels[$master->payment_method] ?? ucfirst(str_replace('_', ' ', $master->payment_method))) : null)
            @php($voucherCode = $master->purchase_order_reference ?: 'PUR-'.str_pad((string) $master->id, 3, '0', STR_PAD_LEFT))
            <tr class="purchase-voucher-row">
                <td>
                    <span class="ui-cell-main">{{ $master->received_at?->format('M j, Y') }}</span>
                    <span class="ui-cell-sub">by {{ $master->recordedBy?->name ?? '—' }}</span>
                </td>
                <td>
                    <span class="ui-cell-main ui-code" title="{{ $voucherCode }}">{{ $voucherCode }}</span>
                    @if ($paymentLabel)
                        <span class="ui-cell-sub">{{ $paymentLabel }}</span>
                    @endif
                </td>
                <td>
                    <span class="ui-cell-main" title="{{ $master->supplier }}">{{ $master->supplier }}</span>
                </td>
                <td class="ui-col-num">
                    <span class="ui-cell-main">{{ $voucherItemCount }} {{ \Illuminate\Support\Str::plural('item', $voucherItemCount) }}</span>
                    <span class="ui-cell-sub">{{ $voucherUnits }} {{ \Illuminate\Support\Str::plural('unit', $voucherUnits) }}</span>
                </td>
                <td class="ui-col-num">
                    <span class="ui-cell-main purchase-voucher-total">{{ $formatAmount($master->total()) }}</span>
                    @if ((float) $master->discount > 0)
                        <span class="ui-cell-sub">Disc. {{ $formatAmount((float) $master->discount) }}</span>
                    @endif
                </td>
                <td>
                    <div class="purchase-progress-cell">
                        <x-badge :tone="$voucherTone">{{ $voucherStatusLabel }}</x-badge>
                        <div class="purchase-progress-bar" aria-hidden="true">
                            <span class="purchase-progress-fill" data-tone="{{ $voucherTone }}" style="width: {{ $voucherPercent }}%"></span>
                        </div>
                        <span class="ui-cell-sub">{{ $voucherAllocated }} of {{ $voucherUnits }} allocated{{ $voucherRemaining > 0 ? ' · '.$voucherRemaining.' left' : '' }}</span>
                    </div>
                </td>
                <td>
                    @if ($master->invoice_path)
                        <a class="ui-link purchase-invoice-link" href="{{ route('operations.attachments.download', ['type' => 'invoice', 'id' => $master->id]) }}">
                            <x-icon name="download" /><span>Download</span>
                        </a>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td class="ui-col-actions">
                    <div class="ui-actions">
                        <a
                            class="ui-btn ui-btn-secondary ui-btn-sm purchase-action-icon"
                            href="{{ route('operations.purchases.show', $master) }}"
                            aria-label="View details"
                        >
                            <x-icon name="eye" />
                            <span class="sr-only">View details</span>
                        </a>
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="8" :title="$emptyTitle" :message="$emptyMessage">
                <a class="ui-btn ui-btn-primary ui-btn-sm" href="{{ route('operations.purchases.create') }}"><x-icon name="plus" /> Record purchase</a>
            </x-table.empty>
        @endforelse
    </tbody>
    <x-slot:footer>{{ $purchaseVouchers->links() }}</x-slot:footer>
</x-table>
