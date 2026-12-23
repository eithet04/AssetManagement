@php
    $categoryOptions = $categories->pluck('name', 'id')->all();
    $locationOptions = $locations->pluck('name', 'id')->all();
    $conditionOptions = ['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance'];
    $selectedPurchase = old('_dialog') === 'asset-create' ? old('purchase_record_id') : $prefillPurchaseId;
    $initialQuantity = old('_dialog') === 'asset-create' ? (int) old('registration_quantity', 1) : 1;
    $oldUnitDetails = old('_dialog') === 'asset-create' ? old('unit_details', []) : [];
@endphp

<x-layouts.app title="Register asset" section="Assets" contentClass="purchase-entry-content">
    <div class="purchase-entry-page asset-entry-page">
        <x-page-header title="Register asset">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.assets') }}">
                    <x-icon name="chevron-left" /> Back to asset register
                </a>
            </x-slot:actions>
        </x-page-header>

        <form
            class="purchase-entry-form asset-entry-form"
            method="POST"
            action="{{ route('operations.assets.store') }}"
            data-asset-register-page
            data-next-asset-code="{{ $nextAssetCode }}"
            data-next-serial-number="{{ $nextSerialNumber }}"
            data-currency="{{ $currency }}"
        >
            @csrf
            <input type="hidden" name="_dialog" value="asset-create">
            <input type="hidden" name="_from_page" value="asset-create">
            <input type="hidden" name="status" value="available">

            <div class="purchase-entry-main">
                <x-flash-messages />
                {{-- Source --}}
                <section class="ui-card purchase-entry-card" aria-labelledby="asset-source-heading">
                    <div class="purchase-entry-heading">
                        <div class="purchase-entry-heading-main">
                            <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="purchases" /></span>
                            <div><h2 id="asset-source-heading">Source</h2></div>
                        </div>
                        <span class="purchase-entry-item-count" data-asset-source-badge>Standalone</span>
                    </div>

                    <div class="asset-entry-source-body">
                        <div class="asset-entry-source-row">
                            <x-form.field scope="asset-create" name="purchase_record_id" label="From a purchase (optional)" id="asset-create-purchase">
                                <select class="ui-control" id="asset-create-purchase" name="purchase_record_id" data-purchase-picker>
                                    <option value="">Not from a purchase</option>
                                    @foreach ($purchasesToRegister as $purchase)
                                        <option
                                            value="{{ $purchase->id }}"
                                            @selected((string) $selectedPurchase === (string) $purchase->id)
                                            data-name="{{ $purchase->itemLabel() }}"
                                            data-category="{{ $purchase->category_id }}"
                                            data-brand="{{ $purchase->brand }}"
                                            data-model="{{ $purchase->model }}"
                                            data-date="{{ $purchase->purchaseMaster->received_at?->format('Y-m-d') }}"
                                            data-cost="{{ $purchase->purchase_cost }}"
                                            data-supplier="{{ $purchase->purchaseMaster->supplier }}"
                                            data-category-name="{{ $purchase->category?->name }}"
                                            data-reference="{{ $purchase->purchaseMaster->purchase_order_reference }}"
                                            data-quantity="{{ $purchase->quantity }}"
                                            data-registered="{{ $purchase->registered_assets_count }}"
                                            data-remaining="{{ $purchase->remainingToRegister() }}"
                                        >
                                            {{ $purchase->itemLabel() }} · {{ $purchase->purchaseMaster->supplier }} ({{ $purchase->registered_assets_count }} of {{ $purchase->quantity }} registered)
                                        </option>
                                    @endforeach
                                </select>
                            </x-form.field>

                            <div class="asset-entry-qty-wrap" data-purchase-quantity-field hidden>
                                <x-form.field scope="asset-create" name="registration_quantity" label="Quantity to register" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" :value="$initialQuantity" required data-registration-quantity data-positive-int data-max="1" disabled />
                            </div>
                        </div>

                        <div class="asset-entry-purchase-summary" data-purchase-registration-summary hidden role="status">
                            <div class="asset-entry-purchase-facts">
                                <div><span>Item name</span><strong data-purchase-name></strong></div>
                                <div><span>Item type</span><strong data-purchase-category></strong></div>
                                <div><span>Brand</span><strong data-purchase-brand></strong></div>
                                <div><span>Model</span><strong data-purchase-model></strong></div>
                                <div><span>Purchase date</span><strong data-purchase-date></strong></div>
                                <div><span>Unit price</span><strong data-purchase-cost></strong></div>
                                <div><span>Voucher / PO</span><strong data-purchase-reference></strong></div>
                                <div><span>Supplier</span><strong data-purchase-supplier></strong></div>
                            </div>
                            <div class="asset-entry-purchase-counts" aria-label="Purchase registration progress">
                                <span class="asset-count-pill"><span>Purchased</span><strong data-purchased-quantity>0</strong></span>
                                <span class="asset-count-pill"><span>Registered</span><strong data-registered-quantity>0</strong></span>
                                <span class="asset-count-pill is-highlight"><span>Remaining</span><strong data-remaining-quantity>0</strong></span>
                            </div>
                        </div>
                    </div>
                </section>

                {{-- Asset details --}}
                <section class="ui-card purchase-entry-card" aria-labelledby="asset-details-heading">
                    <div class="purchase-entry-heading">
                        <div class="purchase-entry-heading-main">
                            <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="assets" /></span>
                            <div><h2 id="asset-details-heading">Asset details</h2></div>
                        </div>
                        <span class="purchase-entry-item-count" data-asset-unit-badge>1 asset</span>
                    </div>

                    <div class="asset-entry-grid" data-single-asset-fields>
                        <div data-asset-code-field>
                            <x-form.field scope="asset-create" name="asset_code" label="Asset code" :placeholder="'Auto: '.$nextAssetCode" maxlength="255" />
                        </div>
                        <div data-single-serial-field>
                            <x-form.field scope="asset-create" name="serial_number" label="Serial number" :placeholder="'Auto: '.$nextSerialNumber" maxlength="255" />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.field scope="asset-create" name="name" label="Asset name" placeholder="e.g. Dell Latitude 5440" required maxlength="255" />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.field scope="asset-create" name="category_id" label="Item" type="select" :options="$categoryOptions" placeholder="Select item" required />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.brand-picker name="brand_id" :value="old('brand_id')" :brands="$brands" />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.field scope="asset-create" name="model" label="Model" placeholder="Model" maxlength="255" />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.field scope="asset-create" name="purchase_date" label="Purchase date" type="date" :max="now()->toDateString()" />
                        </div>
                        <div data-standalone-purchase-field>
                            <x-form.field scope="asset-create" name="purchase_cost" label="Purchase cost" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" placeholder="Enter amount" />
                        </div>
                    </div>

                    {{-- Batch units list (replaces generic Unit 1, Unit 2 with generated serial numbers) --}}
                    <div class="asset-entry-batch-wrap" data-batch-unit-details hidden>
                        @if (old('_dialog') === 'asset-create' && $errors->hasAny(['registration_serial_numbers', 'serial_number']))
                            <p class="ui-error asset-entry-batch-error">{{ $errors->first('registration_serial_numbers') ?: $errors->first('serial_number') }}</p>
                        @endif
                        <div class="purchase-entry-table-wrap">
                            <div class="purchase-entry-table-scroll">
                                <table class="asset-entry-units-table">
                                    <thead>
                                        <tr>
                                            <th scope="col">Serial number</th>
                                            <th scope="col">Asset code</th>
                                            <th scope="col">Custom serial (optional)</th>
                                            <th scope="col">Storage location</th>
                                            <th scope="col">Condition</th>
                                        </tr>
                                    </thead>
                                    <tbody data-unit-list></tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                </section>

                {{-- Bottom 2-column split: Notes + Condition & storage --}}
                <div class="purchase-entry-bottom" data-asset-bottom>
                    <section class="ui-card purchase-entry-card" aria-labelledby="asset-notes-heading">
                        <div class="purchase-entry-heading">
                            <div class="purchase-entry-heading-main">
                                <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="edit" /></span>
                                <div><h2 id="asset-notes-heading">Notes</h2></div>
                            </div>
                        </div>
                        <div class="asset-entry-stack">
                            <x-form.field scope="asset-create" name="description" label="Description" type="textarea" rows="3" maxlength="300" placeholder="Optional specifications or asset details" />
                            <x-form.field scope="asset-create" name="remarks" label="Remarks" maxlength="300" placeholder="Optional remarks" />
                        </div>
                    </section>

                    <section class="ui-card purchase-entry-card" aria-labelledby="asset-storage-heading" data-condition-storage-card>
                        <div class="purchase-entry-heading">
                            <div class="purchase-entry-heading-main">
                                <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="locations" /></span>
                                <div><h2 id="asset-storage-heading">Condition and storage</h2></div>
                            </div>
                        </div>
                        <div class="asset-entry-stack">
                            <x-form.field scope="asset-create" name="location_id" label="Storage location" type="select" :options="$locationOptions" placeholder="No location" />
                            <x-form.field scope="asset-create" name="condition" label="Condition" type="select" :options="$conditionOptions" value="good" required />
                            <div class="asset-entry-status-row">
                                <span>Starting status</span>
                                <x-badge status="available" />
                            </div>
                        </div>
                    </section>
                </div>
            </div>

            <footer class="purchase-entry-footer">
                <div class="purchase-entry-footer-meta">
                    <a class="ui-btn ui-btn-ghost" href="{{ route('operations.assets') }}">Cancel</a>
                </div>
                <div class="purchase-entry-footer-actions">
                    <button class="ui-btn ui-btn-primary" type="submit" data-asset-submit>
                        <span data-asset-submit-label>Register asset</span>
                        <x-icon name="arrow-right" />
                    </button>
                </div>
            </footer>
        </form>
    </div>
</x-layouts.app>

<template id="asset-unit-row-template">
    <tr data-unit-row>
        <td class="asset-unit-serial-cell">
            <span class="asset-unit-serial-badge" data-unit-serial-badge></span>
        </td>
        <td class="asset-unit-code-cell">
            <span class="asset-unit-code-chip" data-unit-code-chip></span>
        </td>
        <td>
            <input class="ui-control" type="text" maxlength="255" data-unit-serial-input autocomplete="off">
        </td>
        <td>
            <select class="ui-control" data-unit-location>
                <option value="">No location</option>
                @foreach ($locationOptions as $id => $label)
                    <option value="{{ $id }}">{{ $label }}</option>
                @endforeach
            </select>
        </td>
        <td>
            <select class="ui-control" data-unit-condition>
                @foreach ($conditionOptions as $value => $label)
                    <option value="{{ $value }}">{{ $label }}</option>
                @endforeach
            </select>
        </td>
    </tr>
</template>

<script>
(() => {
    const form = document.querySelector('[data-asset-register-page]');
    if (!form) return;

    const picker = form.querySelector('[data-purchase-picker]');
    const quantityField = form.elements.namedItem('registration_quantity');
    const quantityWrapper = form.querySelector('[data-purchase-quantity-field]');
    const summary = form.querySelector('[data-purchase-registration-summary]');
    const sourceBadge = form.querySelector('[data-asset-source-badge]');
    const unitBadge = form.querySelector('[data-asset-unit-badge]');
    const singleFields = form.querySelector('[data-single-asset-fields]');
    const codeWrapper = form.querySelector('[data-asset-code-field]');
    const codeField = form.elements.namedItem('asset_code');
    const singleSerialWrapper = form.querySelector('[data-single-serial-field]');
    const singleSerialField = form.elements.namedItem('serial_number');
    const defaultLocationField = form.elements.namedItem('location_id');
    const defaultConditionField = form.elements.namedItem('condition');
    const bottomGrid = form.querySelector('[data-asset-bottom]');
    const conditionStorageCard = form.querySelector('[data-condition-storage-card]');
    const unitWrapper = form.querySelector('[data-batch-unit-details]');
    const unitList = form.querySelector('[data-unit-list]');
    const unitTemplate = document.querySelector('#asset-unit-row-template');
    const submitLabel = form.querySelector('[data-asset-submit-label]');
    const oldUnitDetails = @json($oldUnitDetails);
    const currency = form.dataset.currency || 'USD';

    const purchaseFacts = {
        name: 'name',
        category: 'categoryName',
        brand: 'brand',
        model: 'model',
        date: 'date',
        cost: 'cost',
        reference: 'reference',
        supplier: 'supplier',
    };
    const standaloneFieldNames = ['name', 'category_id', 'brand_id', 'model', 'purchase_date', 'purchase_cost'];

    const formatSequential = (baseValue, offset, fallbackPrefix) => {
        const match = (baseValue || '').match(/^(.*?)(\d+)$/);
        if (!match) return `${fallbackPrefix}${offset + 1}`;
        const nextNum = Number(match[2]) + offset;
        const padded = match[2].length > 1 ? String(nextNum).padStart(match[2].length, '0') : String(nextNum);
        return `${match[1]}${padded}`;
    };

    const syncUnits = (count, isBatch) => {
        unitWrapper.hidden = !isBatch;
        if (!isBatch) {
            unitList.replaceChildren();
            return;
        }

        while (unitList.children.length > count) {
            unitList.lastElementChild.remove();
        }

        while (unitList.children.length < count) {
            const index = unitList.children.length;
            const autoSerial = formatSequential(form.dataset.nextSerialNumber, index, 'SN-');
            const autoCode = formatSequential(form.dataset.nextAssetCode, index, 'AST-');
            const row = unitTemplate.content.firstElementChild.cloneNode(true);
            const serialBadge = row.querySelector('[data-unit-serial-badge]');
            const codeChip = row.querySelector('[data-unit-code-chip]');
            const serialInput = row.querySelector('[data-unit-serial-input]');
            const locationSelect = row.querySelector('[data-unit-location]');
            const conditionSelect = row.querySelector('[data-unit-condition]');

            serialBadge.textContent = autoSerial;
            serialBadge.dataset.autoSerial = autoSerial;
            codeChip.textContent = autoCode;

            serialInput.name = `unit_details[${index}][serial_number]`;
            serialInput.placeholder = `Auto: ${autoSerial}`;
            serialInput.setAttribute('aria-label', `Serial number for ${autoSerial}`);

            locationSelect.name = `unit_details[${index}][location_id]`;
            conditionSelect.name = `unit_details[${index}][condition]`;

            const saved = oldUnitDetails[index];
            if (saved) {
                if (saved.serial_number) {
                    serialInput.value = saved.serial_number;
                    serialBadge.textContent = saved.serial_number;
                }
                if (saved.location_id !== undefined && saved.location_id !== null) {
                    locationSelect.value = String(saved.location_id);
                }
                if (saved.condition) {
                    conditionSelect.value = String(saved.condition);
                }
            } else {
                locationSelect.value = defaultLocationField.value;
                conditionSelect.value = defaultConditionField.value || 'good';
            }

            serialInput.addEventListener('input', () => {
                const typed = serialInput.value.trim();
                serialBadge.textContent = typed || serialBadge.dataset.autoSerial;
            });

            unitList.append(row);
        }
    };

    const syncRegistrationFields = () => {
        const option = picker.selectedOptions[0];
        const hasPurchase = Boolean(option?.value);
        const remaining = hasPurchase ? Number(option.dataset.remaining) : 0;

        summary.hidden = !hasPurchase;
        sourceBadge.textContent = hasPurchase ? 'Linked purchase' : 'Standalone';
        form.querySelectorAll('[data-standalone-purchase-field]').forEach((wrapper) => {
            wrapper.hidden = hasPurchase;
        });
        standaloneFieldNames.forEach((name) => {
            const field = form.elements.namedItem(name);
            if (field) field.disabled = hasPurchase;
        });

        quantityWrapper.hidden = !hasPurchase;
        quantityField.disabled = !hasPurchase;

        if (hasPurchase) {
            Object.entries(purchaseFacts).forEach(([label, key]) => {
                let value = option.dataset[key] || '—';
                if (label === 'cost' && value !== '—') {
                    const numeric = Number(value);
                    value = `${currency} ${numeric.toLocaleString('en-US', { minimumFractionDigits: numeric % 1 === 0 ? 0 : 2, maximumFractionDigits: 2 })}`;
                }
                if (label === 'date' && value !== '—') {
                    value = new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                }
                summary.querySelector(`[data-purchase-${label}]`).textContent = value;
            });
            summary.querySelector('[data-purchased-quantity]').textContent = option.dataset.quantity;
            summary.querySelector('[data-registered-quantity]').textContent = option.dataset.registered;
            summary.querySelector('[data-remaining-quantity]').textContent = option.dataset.remaining;
            quantityField.dataset.max = String(remaining);
            if (quantityField.value !== '') {
                const parsed = Number(quantityField.value);
                if (!Number.isInteger(parsed) || parsed < 1) {
                    quantityField.value = '1';
                } else if (parsed > remaining) {
                    quantityField.value = String(remaining);
                }
            }
        }

        const parsedQty = Number(quantityField.value);
        const count = hasPurchase ? Math.max(1, Math.min(Number.isInteger(parsedQty) && parsedQty >= 1 ? parsedQty : 1, remaining)) : 1;
        const isBatch = hasPurchase && count > 1;

        codeWrapper.hidden = isBatch;
        codeField.disabled = isBatch;
        if (isBatch) codeField.value = '';

        singleSerialWrapper.hidden = isBatch;
        singleSerialField.disabled = isBatch;
        if (isBatch) singleSerialField.value = '';

        singleFields.hidden = isBatch;
        if (conditionStorageCard) conditionStorageCard.hidden = isBatch;
        if (bottomGrid) bottomGrid.classList.toggle('is-single-column', isBatch);
        syncUnits(count, isBatch);

        unitBadge.textContent = count === 1 ? '1 asset' : `${count} assets`;
        submitLabel.textContent = hasPurchase
            ? `Register ${count} ${count === 1 ? 'asset' : 'assets'}`
            : 'Register asset';
        form.dataset.confirm = hasPurchase
            ? `Register ${count} ${count === 1 ? 'asset' : 'assets'} from ${option.dataset.name}? Each unit will get its own unique asset code and serial number.`
            : 'Register this asset? It will be created as its own asset record.';
    };

    picker.addEventListener('change', () => {
        if (picker.value) {
            const remaining = Number(picker.selectedOptions[0]?.dataset.remaining || 1);
            quantityField.value = String(Math.min(1, remaining));
        }
        syncRegistrationFields();
    });

    quantityField.addEventListener('input', syncRegistrationFields);

    defaultLocationField.addEventListener('change', () => {
        unitList.querySelectorAll('[data-unit-location]').forEach((select) => {
            if (!select.dataset.touched) select.value = defaultLocationField.value;
        });
    });

    defaultConditionField.addEventListener('change', () => {
        unitList.querySelectorAll('[data-unit-condition]').forEach((select) => {
            if (!select.dataset.touched) select.value = defaultConditionField.value;
        });
    });

    unitList.addEventListener('change', (event) => {
        if (event.target.matches('[data-unit-location], [data-unit-condition]')) {
            event.target.dataset.touched = '1';
        }
    });

    syncRegistrationFields();
})();
</script>
