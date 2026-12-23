@php
    $categoryOptions = $categories->pluck('name', 'id')->all();
    $supplierOptions = $suppliers->where('is_active', true)->pluck('name', 'id')->all();
    $canRegister = in_array($role, ['admin', 'asset_controller'], true);
    $currencyCode = $currency ?? 'USD';
    $formatAmount = fn (float $amount) => rtrim(rtrim(number_format($amount, 2, '.', ','), '0'), '.');
    $paymentLabels = ['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other'];
    $voucherCode = $master->purchase_order_reference ?: 'PUR-'.str_pad((string) $master->id, 3, '0', STR_PAD_LEFT);
    $paymentLabel = $master->payment_method ? ($paymentLabels[$master->payment_method] ?? ucfirst(str_replace('_', ' ', $master->payment_method))) : '—';
    $voucherItems = $master->items;
    $subtotal = (float) $voucherItems->sum(fn ($item) => $item->totalCost());
    $voucherUnits = (int) $voucherItems->sum('quantity');
    $voucherAllocated = (int) $voucherItems->sum(fn ($item) => (int) $item->registered_assets_count + $item->receivedConsumableQuantity());
    $voucherRemaining = max(0, $voucherUnits - $voucherAllocated);
    $voucherPercent = $voucherUnits > 0 ? min(100, (int) round(($voucherAllocated / $voucherUnits) * 100)) : 0;
    $voucherTone = $voucherRemaining === 0 ? 'success' : ($voucherAllocated === 0 ? 'neutral' : 'warning');
    $voucherStatusLabel = $voucherRemaining === 0 ? 'Fully Allocated' : ($voucherAllocated === 0 ? 'Pending Intake' : 'Partially Allocated');
@endphp

<x-layouts.app :title="$voucherCode" section="Purchases" contentClass="purchase-show-content">
    <div class="ui-page purchase-show-page">
        <div class="purchase-show-topbar">
            <a class="purchase-show-back" href="{{ route('operations.purchases') }}">
                <x-icon name="chevron-left" />
                <span>Back to purchases</span>
            </a>
            @if ($master->invoice_path)
                <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('operations.attachments.download', ['type' => 'invoice', 'id' => $master->id]) }}">
                    <x-icon name="download" /> Download invoice
                </a>
            @endif
        </div>

        <x-flash-messages />

        {{-- Aesthetic Frosted Voucher Card --}}
        <section class="ui-card purchase-voucher-card" aria-label="Voucher summary">
            <div class="purchase-voucher-top">
                <div class="purchase-voucher-identity">
                    <div class="purchase-voucher-eyebrow">
                        <span class="purchase-voucher-code">{{ $voucherCode }}</span>
                        <x-badge :tone="$voucherTone">{{ $voucherStatusLabel }}</x-badge>
                    </div>
                    <h1 class="purchase-voucher-supplier">{{ $master->supplier ?: 'Unknown supplier' }}</h1>
                </div>

                <div class="purchase-voucher-amount-block">
                    <span class="purchase-voucher-amount-label">Grand total</span>
                    <div class="purchase-voucher-amount-value">
                        <span class="purchase-voucher-currency">{{ $currencyCode }}</span>
                        <strong>{{ $formatAmount($master->total()) }}</strong>
                    </div>
                </div>
            </div>

            <div class="purchase-voucher-rail">
                <div class="purchase-voucher-rail-item">
                    <span class="purchase-voucher-rail-label">Purchase date</span>
                    <strong class="purchase-voucher-rail-value">{{ $master->received_at?->format('M j, Y') ?? '—' }}</strong>
                </div>
                <div class="purchase-voucher-rail-item">
                    <span class="purchase-voucher-rail-label">Payment</span>
                    <strong class="purchase-voucher-rail-value">{{ $paymentLabel }}</strong>
                </div>
                <div class="purchase-voucher-rail-item">
                    <span class="purchase-voucher-rail-label">Recorded by</span>
                    <strong class="purchase-voucher-rail-value">{{ $master->recordedBy?->name ?? '—' }}</strong>
                </div>
                <div class="purchase-voucher-rail-item">
                    <div class="purchase-voucher-rail-progress-head">
                        <span class="purchase-voucher-rail-label">Allocation</span>
                        <strong class="purchase-voucher-rail-value">{{ $voucherAllocated }} / {{ $voucherUnits }} {{ \Illuminate\Support\Str::plural('unit', $voucherUnits) }}</strong>
                    </div>
                    <div class="purchase-progress-bar purchase-voucher-rail-bar" aria-hidden="true">
                        <span class="purchase-progress-fill" data-tone="{{ $voucherTone }}" style="width: {{ $voucherPercent }}%"></span>
                    </div>
                </div>
            </div>
        </section>

        {{-- Purchased Items Card with Invoice Footer --}}
        <section class="ui-card purchase-show-items-card" aria-labelledby="voucher-items-heading">
            <div class="purchase-show-items-head">
                <div class="purchase-entry-heading-main">
                    <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="categories" /></span>
                    <div><h2 id="voucher-items-heading">Purchased items</h2></div>
                </div>
                <span class="purchase-entry-item-count">{{ $voucherItems->count() }} {{ \Illuminate\Support\Str::plural('item', $voucherItems->count()) }} · {{ $voucherUnits }} {{ \Illuminate\Support\Str::plural('unit', $voucherUnits) }}</span>
            </div>

            <div class="purchase-show-items-wrap">
                <div class="purchase-voucher-items-scroll">
                    <table class="purchase-voucher-items-table">
                        <thead>
                            <tr>
                                <th>Item</th>
                                <th class="ui-col-num">Qty</th>
                                <th class="ui-col-num">Unit cost ({{ $currencyCode }})</th>
                                <th class="ui-col-num">Subtotal ({{ $currencyCode }})</th>
                                <th>Inventory progress</th>
                                <th class="ui-col-actions">Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($voucherItems as $purchase)
                                @php($itemIcon = \App\Support\AssetIcon::for($purchase->category))
                                @php($remaining = $purchase->remainingToRegister())
                                @php($allocated = (int) $purchase->registered_assets_count + $purchase->receivedConsumableQuantity())
                                @php($progressPercent = $purchase->quantity > 0 ? min(100, (int) round(($allocated / $purchase->quantity) * 100)) : 0)
                                @php($typeLabel = $purchase->inventory_type === 'consumable' ? 'Consumable stock' : 'Asset registration')
                                @php($itemSub = collect([$typeLabel, $purchase->brand, $purchase->model])->filter()->implode(' · '))
                                @php($progressTone = $allocated === 0 ? 'neutral' : ($remaining === 0 ? 'success' : 'warning'))
                                <tr>
                                    <td>
                                        <div class="ui-asset-cell">
                                            <span class="ui-asset-icon" aria-hidden="true"><x-icon :name="$itemIcon" /></span>
                                            <span>
                                                <span class="ui-cell-main" title="{{ $purchase->itemLabel() }}">{{ $purchase->itemLabel() }}</span>
                                                <span class="ui-cell-sub purchase-item-meta" title="{{ $itemSub }}">{{ $itemSub }}</span>
                                            </span>
                                        </div>
                                    </td>
                                    <td class="ui-col-num">{{ $purchase->quantity }}</td>
                                    <td class="ui-col-num">{{ $formatAmount((float) $purchase->purchase_cost) }}</td>
                                    <td class="ui-col-num">{{ $formatAmount($purchase->totalCost()) }}</td>
                                    <td>
                                        <div class="purchase-progress-cell">
                                            @if ($remaining === 0)
                                                <x-badge tone="success">{{ $purchase->inventory_type === 'consumable' ? 'Fully Received' : 'Fully Registered' }}</x-badge>
                                            @elseif ($allocated === 0)
                                                <x-badge tone="neutral">{{ $purchase->inventory_type === 'consumable' ? 'Not Received' : 'Not Registered' }}</x-badge>
                                            @else
                                                <x-badge tone="warning">{{ $purchase->inventory_type === 'consumable' ? 'Partially Received' : 'Partially Registered' }}</x-badge>
                                            @endif
                                            <div class="purchase-progress-bar" aria-hidden="true">
                                                <span class="purchase-progress-fill" data-tone="{{ $progressTone }}" style="width: {{ $progressPercent }}%"></span>
                                            </div>
                                            <span class="ui-cell-sub">{{ $allocated }} of {{ $purchase->quantity }} allocated{{ $remaining > 0 ? ' · '.$remaining.' left' : '' }}</span>
                                        </div>
                                    </td>
                                    <td class="ui-col-actions">
                                        <div class="ui-actions">
                                            @if ($canRegister && $remaining > 0 && $purchase->inventory_type === 'asset')
                                                <a class="ui-btn ui-btn-primary ui-btn-sm purchase-action-icon" href="{{ route('operations.assets.create', ['purchase' => $purchase->id]) }}" title="Register assets" aria-label="Register assets"><x-icon name="verification" /></a>
                                            @endif
                                            @if ($canRegister && $remaining > 0 && $purchase->inventory_type === 'consumable')
                                                <a class="ui-btn ui-btn-primary ui-btn-sm purchase-action-icon" href="{{ route('operations.consumables.index', ['q' => $purchase->category?->name, 'item_id' => $purchase->category_id, 'brand_id' => $purchase->brand_id, 'purchase' => $purchase->id]) }}" title="Receive stock" aria-label="Receive stock"><x-icon name="download" /></a>
                                            @endif
                                            <button class="ui-btn ui-btn-secondary ui-btn-sm purchase-action-icon" type="button" data-dialog-open="edit-purchase-{{ $purchase->id }}" title="Edit purchase item" aria-label="Edit purchase item"><x-icon name="edit" /></button>
                                            @if ($role !== 'finance_officer' && $purchase->receivedConsumableQuantity() === 0)
                                                <x-delete-button :action="route('operations.records.destroy', ['type' => 'purchase', 'record' => $purchase->id])" confirm="Delete this purchase item? It will be soft-deleted; registered assets and invoice references remain available in history." icon="disposals" tooltip="Delete purchase item" aria-label="Delete purchase item" class="purchase-action-icon" />
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="6" title="No items on this voucher." message="All items on this voucher have been removed." />
                            @endforelse
                        </tbody>
                    </table>
                </div>

                <div class="purchase-show-ledger-foot">
                    <div class="purchase-show-ledger-notes">
                        @if ($master->notes)
                            <span>Notes</span>
                            <p>{{ $master->notes }}</p>
                        @endif
                    </div>
                    <dl class="purchase-show-ledger">
                        <div>
                            <dt>Subtotal</dt>
                            <dd>{{ $currencyCode }} {{ $formatAmount($subtotal) }}</dd>
                        </div>
                        @if ((float) $master->discount > 0)
                            <div>
                                <dt>Discount</dt>
                                <dd>- {{ $currencyCode }} {{ $formatAmount((float) $master->discount) }}</dd>
                            </div>
                        @endif
                        <div class="is-grand-total">
                            <dt>Grand total</dt>
                            <dd>{{ $currencyCode }} {{ $formatAmount($master->total()) }}</dd>
                        </div>
                    </dl>
                </div>
            </div>
        </section>
    </div>
</x-layouts.app>

@foreach ($voucherItems as $purchase)
    @php($scope = 'edit-purchase-'.$purchase->id)
    @php($editSupplierOptions = $supplierOptions)
    @if ($master->supplier_id && ! ($suppliers->firstWhere('id', $master->supplier_id)?->is_active ?? false))
        @php($editSupplierOptions[$master->supplier_id] = $master->supplier)
    @endif
    <x-dialog-form :id="$scope" title="Edit purchase item" :action="route('operations.records.update', ['type' => 'purchase', 'record' => $purchase->id])" method="PUT" size="lg">
        <x-form.field :scope="$scope" name="inventory_type" label="Inventory use" type="select" :options="['asset' => 'Asset registration', 'consumable' => 'Consumable stock']" :value="$purchase->inventory_type" required />
        <x-form.field :scope="$scope" name="item_name" label="Item name" :value="$purchase->itemLabel()" required maxlength="255" />
        <x-form.field :scope="$scope" name="category_id" label="Item type" type="select" :options="$categoryOptions" :value="$purchase->category_id" required />
        <x-form.brand-picker name="brand_id" :value="$purchase->brand_id" :brands="$brands" />
        <x-form.field :scope="$scope" name="model" label="Model" :value="$purchase->model" maxlength="255" />
        <x-form.field :scope="$scope" name="quantity" label="Quantity" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int :data-min="max(1, $purchase->registered_assets_count + $purchase->receivedConsumableQuantity())" data-max="1000" :value="$purchase->quantity" required />
        <x-form.field :scope="$scope" name="purchase_cost" label="Unit price" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" :value="$purchase->purchase_cost" placeholder="Enter price" required />
        <x-form.field :scope="$scope" name="supplier_id" label="Supplier" type="select" :options="$editSupplierOptions" :value="$master->supplier_id" required />
        <x-form.field :scope="$scope" name="purchase_order_reference" label="Purchase reference" :value="$master->purchase_order_reference" maxlength="255" />
        <x-form.field :scope="$scope" name="received_at" label="Purchase date" type="date" :value="$master->received_at?->format('Y-m-d')" :max="today()->toDateString()" required />
        <x-form.field :scope="$scope" name="description" label="Description" type="textarea" rows="2" maxlength="300" :value="$purchase->description" :wide="true" />
    </x-dialog-form>
@endforeach
