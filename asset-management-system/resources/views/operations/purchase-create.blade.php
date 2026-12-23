@php
    $itemOptions = $categories->pluck('name', 'id')->all();
    $brandOptions = $brands->where('is_active', true)->pluck('name', 'id')->all();
    $supplierOptions = $suppliers->pluck('name', 'id')->all();
    $savedItems = $draft?->draft_payload['items'] ?? $draft?->items->map(fn ($item) => $item->only(['category_id', 'brand_id', 'model', 'inventory_type', 'quantity', 'purchase_cost']))->all();
    $initialItems = old('items', $savedItems ?: [[]]);
    $initialItems = is_array($initialItems) && count($initialItems) ? $initialItems : [[]];
    $supplierDetails = $suppliers->mapWithKeys(fn ($supplier) => [$supplier->id => ['name' => $supplier->name, 'description' => $supplier->description]])->all();
@endphp

<x-layouts.app :title="$draft ? 'Edit purchase draft' : 'Record purchase'" section="Purchases" contentClass="purchase-entry-content">
    <div class="purchase-entry-page">
        <x-page-header :title="$draft ? 'Edit purchase draft' : 'Record purchase'">
            <x-slot:actions>
                @if ($draft)
                    <x-badge tone="warning">Draft</x-badge>
                @endif
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases') }}">
                    <x-icon name="chevron-left" /> Back to purchases
                </a>
            </x-slot:actions>
        </x-page-header>

        <form class="purchase-entry-form" method="POST" action="{{ route('operations.purchases.store') }}" enctype="multipart/form-data" data-purchase-entry>
            @csrf
            <input type="hidden" name="_dialog" value="purchase-create">
            <input type="hidden" name="master_only" value="1">
            @if ($draft)<input type="hidden" name="draft_id" value="{{ $draft->id }}">@endif

            <div class="purchase-entry-layout">
                <div class="purchase-entry-main">
                    <x-flash-messages />
                    <section class="ui-card purchase-entry-card purchase-entry-info-card" aria-labelledby="purchase-info-heading">
                        <div class="purchase-entry-heading">
                            <div class="purchase-entry-heading-main">
                                <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="purchases" /></span>
                                <div>
                                    <h2 id="purchase-info-heading">Purchase information</h2>
                                </div>
                            </div>
                            <span class="purchase-entry-by">
                                <x-icon name="profile" />
                                Recorded by <strong>{{ $recordedBy->name }}</strong>
                            </span>
                        </div>

                        <div class="purchase-entry-details">
                            <x-form.field scope="purchase-create" name="received_at" label="Purchase date" type="date" :value="$draft ? $draft->received_at?->toDateString() : today()->toDateString()" :max="today()->toDateString()" required />
                            <x-form.field scope="purchase-create" name="purchase_order_reference" label="Voucher / invoice number" :value="$draft?->purchase_order_reference" maxlength="255" placeholder="e.g. INV-2026-1042" />
                            <div class="purchase-entry-supplier">
                                <x-form.field scope="purchase-create" name="supplier_id" label="Supplier" type="select" :options="$supplierOptions" :value="$draft?->supplier_id" placeholder="Select supplier" required data-searchable data-display-selected data-search-label="Search suppliers" />
                                <p class="purchase-entry-supplier-chip" data-supplier-info hidden></p>
                            </div>
                            <x-form.field scope="purchase-create" name="payment_method" label="Payment method" type="select" :options="['cash' => 'Cash', 'bank_transfer' => 'Bank transfer', 'card' => 'Card', 'cheque' => 'Cheque', 'other' => 'Other']" :value="$draft?->payment_method" placeholder="Select payment method" />
                        </div>
                    </section>

                    <section class="ui-card purchase-entry-card purchase-entry-items-card" aria-labelledby="purchase-items-heading">
                        <div class="purchase-entry-heading">
                            <div class="purchase-entry-heading-main">
                                <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="categories" /></span>
                                <div>
                                    <h2 id="purchase-items-heading">Purchased items</h2>
                                </div>
                            </div>
                            <span class="purchase-entry-item-count" data-purchase-item-count>{{ count($initialItems) }} {{ count($initialItems) === 1 ? 'item' : 'items' }}</span>
                        </div>

                        <div class="purchase-entry-table-wrap">
                            <div class="purchase-entry-table-scroll">
                                <table class="purchase-entry-table">
                                    <thead>
                                        <tr>
                                            <th scope="col" class="purchase-col-index">#</th>
                                            <th scope="col">Item name</th>
                                            <th scope="col">Brand</th>
                                            <th scope="col">Model</th>
                                            <th scope="col">Inventory use</th>
                                            <th scope="col" class="purchase-col-num">Qty</th>
                                            <th scope="col" class="purchase-col-num">Unit price</th>
                                            <th scope="col" class="purchase-col-num">Line total</th>
                                            <th scope="col"><span class="sr-only">Action</span></th>
                                        </tr>
                                    </thead>
                                    <tbody data-purchase-items>
                                        @foreach ($initialItems as $index => $item)
                                            <tr data-purchase-item>
                                                <td class="purchase-entry-row-index"><span data-row-index>{{ $loop->iteration }}</span></td>
                                                <td><x-form.field scope="purchase-create" :name="'items['.$index.'][category_id]'" label="Item name" type="select" :options="$itemOptions" :value="$item['category_id'] ?? ''" placeholder="Select item" required data-field="category_id" data-searchable data-display-selected data-search-label="Search items" /></td>
                                                <td><x-form.field scope="purchase-create" :name="'items['.$index.'][brand_id]'" label="Brand" type="select" :options="$brandOptions" :value="$item['brand_id'] ?? ''" placeholder="No brand" data-field="brand_id" data-searchable data-display-selected data-search-label="Search brands" /></td>
                                                <td><x-form.field scope="purchase-create" :name="'items['.$index.'][model]'" label="Model" :value="$item['model'] ?? ''" placeholder="Model" maxlength="255" data-field="model" /></td>
                                                <td><x-form.field scope="purchase-create" :name="'items['.$index.'][inventory_type]'" label="Inventory use" type="select" :options="['asset' => 'Asset', 'consumable' => 'Consumable']" :value="$item['inventory_type'] ?? 'asset'" required data-field="inventory_type" /></td>
                                                <td class="purchase-entry-num-cell"><x-form.field scope="purchase-create" :name="'items['.$index.'][quantity]'" label="Quantity" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int data-max="1000" :value="$item['quantity'] ?? 1" required data-field="quantity" /></td>
                                                <td class="purchase-entry-num-cell"><x-form.field scope="purchase-create" :name="'items['.$index.'][purchase_cost]'" label="Unit price" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" :value="$item['purchase_cost'] ?? ''" placeholder="Enter price" required data-field="purchase_cost" /></td>
                                                <td class="purchase-entry-line-total"><output data-item-subtotal>0</output></td>
                                                <td class="purchase-entry-action-cell"><button class="ui-btn ui-btn-ghost ui-btn-sm purchase-entry-remove" type="button" data-purchase-remove aria-label="Remove item {{ $loop->iteration }}" title="Remove item"><x-icon name="disposals" /></button></td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                            <div class="purchase-entry-add-row">
                                <button class="ui-btn ui-btn-secondary purchase-entry-add-btn" type="button" data-purchase-add>
                                    <x-icon name="plus" /> Add another item
                                </button>
                            </div>
                        </div>
                    </section>

                    <div class="purchase-entry-bottom">
                        <section class="ui-card purchase-entry-card purchase-entry-invoice" aria-labelledby="purchase-additional-heading">
                            <div class="purchase-entry-heading">
                                <div class="purchase-entry-heading-main">
                                    <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
                                    <div>
                                        <h2 id="purchase-additional-heading">Additional information</h2>
                                    </div>
                                </div>
                            </div>

                            <div class="purchase-entry-additional">
                                <div class="purchase-entry-upload-box">
                                    <x-form.field scope="purchase-create" name="invoice" label="Invoice / receipt" type="file" accept=".pdf,.jpg,.jpeg,.png" hint="PDF, JPG, or PNG · Maximum 10 MB." />
                                    @if ($draft?->invoice_path)
                                        <p class="purchase-entry-attachment-note">
                                            <x-icon name="check-circle" />
                                            <span>An invoice is already attached. Upload a new file to replace it.</span>
                                        </p>
                                    @endif
                                </div>
                                <x-form.field scope="purchase-create" name="notes" label="Notes / description" type="textarea" :value="$draft?->notes" rows="4" maxlength="300" placeholder="Optional delivery details, warranty terms, or purchase remarks..." />
                            </div>
                        </section>

                        <section class="ui-card purchase-entry-summary" aria-label="Purchase summary">
                            <div class="purchase-entry-heading">
                                <div class="purchase-entry-heading-main">
                                    <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="wallet" /></span>
                                    <div>
                                        <h2>Purchase summary</h2>
                                    </div>
                                </div>
                                <span class="purchase-entry-currency-pill">{{ $currency }}</span>
                            </div>

                            <div class="purchase-entry-stats">
                                <div class="purchase-entry-stat-tile">
                                    <span>Item types</span>
                                    <strong data-purchase-line-count>0</strong>
                                </div>
                                <div class="purchase-entry-stat-tile">
                                    <span>Total quantity</span>
                                    <strong data-purchase-unit-count>0</strong>
                                </div>
                            </div>

                            <div class="purchase-entry-ledger">
                                <div class="purchase-entry-breakdown">
                                    <span>Subtotal</span>
                                    <strong>{{ $currency }} <span data-purchase-subtotal>0</span></strong>
                                </div>

                                <div class="purchase-entry-discount-row">
                                    <x-form.field scope="purchase-create" name="discount" :label="'Discount ('.$currency.')'" type="number" :value="$draft?->discount ?? '0.00'" min="0" max="9999999999.99" step="0.01" data-purchase-discount />
                                </div>

                                <div class="purchase-entry-total">
                                    <div>
                                        <span>Grand total</span>
                                        <small>Net payable after discount</small>
                                    </div>
                                    <strong>{{ $currency }} <span data-purchase-total>0</span></strong>
                                </div>
                            </div>
                        </section>
                    </div>
                </div>
            </div>

            <footer class="purchase-entry-footer">
                <div class="purchase-entry-footer-meta">
                    <a class="ui-btn ui-btn-ghost" href="{{ route('operations.purchases') }}">Cancel</a>
                </div>
                <div class="purchase-entry-footer-actions">
                    <button class="ui-btn ui-btn-secondary" type="submit" name="save_action" value="draft" formnovalidate>Save as draft</button>
                    <button class="ui-btn ui-btn-primary" type="submit" name="save_action" value="submit">Submit purchase <x-icon name="arrow-right" /></button>
                </div>
            </footer>
        </form>
    </div>
</x-layouts.app>

<template id="purchase-item-template">
    <tr data-purchase-item>
        <td class="purchase-entry-row-index"><span data-row-index>1</span></td>
        <td><div class="ui-field"><label class="ui-label">Item name <span class="ui-required">*</span></label><select class="ui-control" data-field="category_id" data-searchable data-display-selected data-search-label="Search items" required><option value="">Select item</option>@foreach ($itemOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div></td>
        <td><div class="ui-field"><label class="ui-label">Brand</label><select class="ui-control" data-field="brand_id" data-searchable data-display-selected data-search-label="Search brands"><option value="">No brand</option>@foreach ($brandOptions as $id => $name)<option value="{{ $id }}">{{ $name }}</option>@endforeach</select></div></td>
        <td><div class="ui-field"><label class="ui-label">Model</label><input class="ui-control" data-field="model" placeholder="Model" maxlength="255"></div></td>
        <td><div class="ui-field"><label class="ui-label">Inventory use <span class="ui-required">*</span></label><select class="ui-control" data-field="inventory_type" required><option value="asset">Asset</option><option value="consumable">Consumable</option></select></div></td>
        <td class="purchase-entry-num-cell"><div class="ui-field"><label class="ui-label">Quantity <span class="ui-required">*</span></label><input class="ui-control" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int data-field="quantity" data-max="1000" value="1" required></div></td>
        <td class="purchase-entry-num-cell"><div class="ui-field"><label class="ui-label">Unit price <span class="ui-required">*</span></label><input class="ui-control" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-field="purchase_cost" data-max="9999999999.99" placeholder="Enter price" required></div></td>
        <td class="purchase-entry-line-total"><output data-item-subtotal>0</output></td>
        <td class="purchase-entry-action-cell"><button class="ui-btn ui-btn-ghost ui-btn-sm purchase-entry-remove" type="button" data-purchase-remove aria-label="Remove item" title="Remove item"><x-icon name="disposals" /></button></td>
    </tr>
</template>

<script>
(() => {
    const form = document.querySelector('[data-purchase-entry]');
    const list = form?.querySelector('[data-purchase-items]');
    const template = document.querySelector('#purchase-item-template');
    if (!form || !list || !template) return;

    const suppliers = @json($supplierDetails);
    const supplierSelect = form.querySelector('[name="supplier_id"]');
    const supplierInfo = form.querySelector('[data-supplier-info]');
    const updateSupplier = () => {
        const supplier = suppliers[supplierSelect.value];
        supplierInfo.textContent = supplier ? [supplier.name, supplier.description].filter(Boolean).join(' · ') : '';
        supplierInfo.hidden = !supplier;
    };
    supplierSelect.addEventListener('change', updateSupplier);
    updateSupplier();

    let nextIndex = Math.max(-1, ...[...list.querySelectorAll('[data-field]')].map((field) => Number(field.name.match(/^items\[(\d+)\]/)?.[1] ?? -1))) + 1;

    const formatAmount = (cents) => {
        const value = cents / 100;
        const hasFraction = Math.abs(cents) % 100 !== 0;
        return new Intl.NumberFormat('en-US', {
            minimumFractionDigits: hasFraction ? 2 : 0,
            maximumFractionDigits: 2,
        }).format(value);
    };

    const recalculate = () => {
        let subtotalCents = 0;
        let units = 0;
        const rows = [...list.querySelectorAll('[data-purchase-item]')];
        rows.forEach((row, index) => {
            const indexLabel = row.querySelector('[data-row-index]');
            if (indexLabel) indexLabel.textContent = String(index + 1);
            const remove = row.querySelector('[data-purchase-remove]');
            remove.disabled = rows.length === 1;
            remove.setAttribute('aria-label', `Remove item ${index + 1}`);
            const quantity = Number(row.querySelector('[data-field="quantity"]').value || 0);
            const price = Number(row.querySelector('[data-field="purchase_cost"]').value || 0);
            const cents = Math.round(price * 100) * quantity;
            subtotalCents += cents;
            units += quantity;
            row.querySelector('[data-item-subtotal]').textContent = formatAmount(cents);
        });
        const discountField = form.querySelector('[data-purchase-discount]');
        const discountCents = Math.round(Number(discountField.value || 0) * 100);
        const discountExceeds = discountCents > subtotalCents;
        discountField.setCustomValidity(discountExceeds ? 'Discount cannot exceed the subtotal.' : '');
        discountField.closest('.ui-field')?.classList.toggle('has-error', discountExceeds);

        const totalCents = Math.max(0, subtotalCents - discountCents);
        const itemText = `${rows.length} ${rows.length === 1 ? 'item' : 'items'}`;
        form.querySelector('[data-purchase-line-count]').textContent = String(rows.length);
        form.querySelector('[data-purchase-unit-count]').textContent = String(units);
        form.querySelector('[data-purchase-subtotal]').textContent = formatAmount(subtotalCents);
        form.querySelector('[data-purchase-total]').textContent = formatAmount(totalCents);
        form.querySelector('[data-purchase-item-count]').textContent = itemText;
    };

    form.querySelector('[data-purchase-add]').addEventListener('click', () => {
        const row = template.content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[data-field]').forEach((field) => {
            field.name = `items[${nextIndex}][${field.dataset.field}]`;
            field.id = `purchase-item-${nextIndex}-${field.dataset.field}`;
            const label = field.closest('.ui-field')?.querySelector('label');
            if (label) label.htmlFor = field.id;
        });
        nextIndex++;
        list.append(row);
        row.querySelectorAll('select[data-searchable]').forEach((select) => window.makeSelectSearchable?.(select));
        recalculate();
        row.querySelector('[data-field="category_id"]').closest('.ui-field').querySelector('input[type="search"]')?.focus();
    });

    list.addEventListener('click', (event) => {
        const remove = event.target.closest('[data-purchase-remove]');
        if (!remove || list.querySelectorAll('[data-purchase-item]').length === 1) return;
        remove.closest('[data-purchase-item]').remove();
        recalculate();
    });

    form.addEventListener('input', recalculate);
    form.addEventListener('change', recalculate);
    recalculate();
})();
</script>
