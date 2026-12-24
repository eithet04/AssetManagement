@php
    $categoryOptions = $categories->pluck('name', 'id')->all();
    $locationOptions = $locations->pluck('name', 'id')->all();
    $departmentOptions = $departments->pluck('name', 'id')->all();
@endphp

<x-page-header :title="$pageTitle">
    <x-slot:actions>
        @if ($role === 'admin')
            <a class="ui-btn ui-btn-secondary" href="{{ route('admin.assets.export.pdf', array_filter($filters ?? [])) }}" target="_blank" rel="noopener"><x-icon name="download" /> Export PDF</a>
            <button class="ui-btn ui-btn-secondary" type="button" data-dialog-open="import-assets"><x-icon name="upload" /> Import</button>
        @endif
        <a class="ui-btn ui-btn-primary" href="{{ route('operations.assets.create') }}"><x-icon name="plus" /> Register asset</a>
    </x-slot:actions>
</x-page-header>

<x-flash-messages />

{{-- Phase 10: purchased items the Asset Controller still has to register, one asset per unit. --}}
@if ($purchasesToRegister->isNotEmpty())
    <section class="ui-card pending-reg-card" id="purchased" aria-labelledby="pending-reg-heading">
        <div class="pending-reg-head">
            <div class="pending-reg-title">
                <span class="pending-reg-icon" aria-hidden="true"><x-icon name="verification" /></span>
                <h2 id="pending-reg-heading">Waiting for registration</h2>
            </div>
            <x-badge tone="warning">{{ $purchasesToRegister->count() }} {{ \Illuminate\Support\Str::plural('item', $purchasesToRegister->count()) }}</x-badge>
        </div>
        <x-table caption="Purchased items to register" class="pending-reg-table">
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Supplier</th>
                    <th>Received</th>
                    <th>Registered</th>
                    <th class="ui-col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($purchasesToRegister as $purchase)
                    @php
                        $pendingIcon = \App\Support\AssetIcon::for($purchase->category);
                        $pendingMeta = collect([$purchase->category?->name, $purchase->brand, $purchase->model])->filter()->implode(' · ');
                        $pendingPercent = $purchase->quantity > 0 ? min(100, (int) round(($purchase->registered_assets_count / $purchase->quantity) * 100)) : 0;
                    @endphp
                    <tr>
                        <td>
                            <div class="ui-asset-cell">
                                <span class="ui-asset-icon" aria-hidden="true"><x-icon :name="$pendingIcon" /></span>
                                <span>
                                    <span class="ui-cell-main" title="{{ $purchase->itemLabel() }}">{{ $purchase->itemLabel() }}</span>
                                    <span class="ui-cell-sub" title="{{ $pendingMeta }}">{{ $pendingMeta }}</span>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="ui-cell-main" title="{{ $purchase->purchaseMaster->supplier }}">{{ $purchase->purchaseMaster->supplier }}</span>
                            @if ($purchase->purchaseMaster->purchase_order_reference)
                                <span class="ui-cell-sub ui-code">{{ $purchase->purchaseMaster->purchase_order_reference }}</span>
                            @else
                                <span class="ui-cell-sub">No voucher reference</span>
                            @endif
                        </td>
                        <td><span class="ui-cell-main">{{ $purchase->purchaseMaster->received_at?->format('M j, Y') }}</span></td>
                        <td>
                            <div class="purchase-progress-cell">
                                <x-badge :tone="$purchase->registered_assets_count > 0 ? 'warning' : 'neutral'">{{ $purchase->registered_assets_count }} of {{ $purchase->quantity }}</x-badge>
                                <div class="purchase-progress-bar" aria-hidden="true">
                                    <span class="purchase-progress-fill" data-tone="{{ $purchase->registered_assets_count > 0 ? 'warning' : 'neutral' }}" style="width: {{ $pendingPercent }}%"></span>
                                </div>
                            </div>
                        </td>
                        <td class="ui-col-actions">
                            <div class="ui-actions">
                                <a class="ui-btn ui-btn-primary ui-btn-sm pending-reg-action-icon" href="{{ route('operations.assets.create', ['purchase' => $purchase->id]) }}" aria-label="Register quantity">
                                    <x-icon name="verification" />
                                    <span class="sr-only">Register quantity</span>
                                </a>
                            </div>
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </x-table>
    </section>
@endif

@if ($errors->import->any())
    <x-alert tone="danger">
        <strong>The CSV file could not be imported:</strong>
        <ul>@foreach ($errors->import->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
    </x-alert>
@endif

<x-table caption="Assets" class="asset-register-table" :id="session('edited_asset_id') && ! $assets->contains('id', session('edited_asset_id')) ? 'asset-row-'.session('edited_asset_id') : null">
    <x-slot:toolbar>
        @php
            $moreActive = collect(['department_id', 'location_id', 'condition'])->filter(fn ($key) => filled($filters[$key] ?? null))->count();
        @endphp
        <x-filter-bar :action="route('operations.assets')" :more-active="$moreActive" :active="collect($filters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty()" id="asset-filters">
            <x-form.field name="q" label="Search" :value="$filters['q'] ?? ''" placeholder="Code, name, serial or item" type="search" id="filter-q" />
            <x-form.field name="category_id" label="Item" type="select" :options="$categoryOptions" placeholder="All items" :value="$filters['category_id'] ?? ''" id="filter-category" />
            <x-form.field name="brand_id" label="Brand" type="select" :options="$brands->pluck('name', 'id')->all()" placeholder="All brands" :value="$filters['brand_id'] ?? ''" id="filter-brand" />
            <x-form.field name="status" label="Status" type="select" :options="$statusOptions" placeholder="All statuses" :value="$filters['status'] ?? ''" id="filter-status" />
            <x-slot:more>
                <x-form.field name="department_id" label="Department" type="select" :options="$departmentOptions" placeholder="All departments" :value="$filters['department_id'] ?? ''" id="filter-department" />
                <x-form.field name="location_id" label="Location" type="select" :options="$locationOptions" placeholder="All locations" :value="$filters['location_id'] ?? ''" id="filter-location" />
                <x-form.field name="condition" label="Condition" type="select" :options="$conditionOptions" placeholder="All conditions" :value="$filters['condition'] ?? ''" id="filter-condition" />
            </x-slot:more>
        </x-filter-bar>
    </x-slot:toolbar>

    <thead>
        <tr>
            <th>Asset</th>
            <th>Item</th>
            <th>Employee</th>
            <th>Location</th>
            <th>Status</th>
            <th class="ui-col-actions">Actions</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($assets as $asset)
            @php
                $activeAssignment = $asset->assignments->firstWhere('closed_at', null);
                $isLocationAssigned = $activeAssignment?->assignment_type === 'location';
                $employeeName = $isLocationAssigned ? null : ($formatName($asset->currentEmployee) ?? null);
                $employeeSub = $employeeName
                    ? ($asset->currentEmployee?->department?->name ?? $activeAssignment?->department?->name ?? 'Employee')
                    : null;
                $locationName = $asset->location?->name ?? ($isLocationAssigned ? $activeAssignment?->location?->name : null);
                $returnTarget = $employeeName ?? $activeAssignment?->location?->name ?? '—';
                $conditionLabel = ucfirst(str_replace('_', ' ', $asset->condition));
                $statusLabel = ucfirst(str_replace('_', ' ', $asset->display_status));
                $showConditionSub = strcasecmp($conditionLabel, $statusLabel) !== 0;
            @endphp
            <tr id="asset-row-{{ $asset->id }}">
                <td><x-asset-cell :asset="$asset" :sub="$asset->asset_code.($asset->serial_number ? ' · '.$asset->serial_number : '')" /></td>
                <td>
                    @if ($asset->category?->name)
                        <span class="asset-category-pill" title="{{ $asset->category->name }}">{{ $asset->category->name }}</span>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td>
                    @if ($employeeName)
                        <span class="ui-cell-main" title="{{ $employeeName }}">{{ $employeeName }}</span>
                        @if ($employeeSub)
                            <span class="ui-cell-sub" title="{{ $employeeSub }}">{{ $employeeSub }}</span>
                        @endif
                    @elseif ($isLocationAssigned || $locationName)
                        <span class="ui-muted">—</span>
                    @else
                        <span class="ui-muted">Unassigned</span>
                    @endif
                </td>
                <td>
                    @if ($locationName)
                        <span class="ui-cell-main asset-location-name" title="{{ $locationName }}">{{ $locationName }}</span>
                        @if ($isLocationAssigned)
                            <span class="ui-cell-sub">Assigned</span>
                        @endif
                    @elseif ($employeeName)
                        <span class="ui-muted">—</span>
                    @else
                        <span class="ui-muted">Unassigned</span>
                    @endif
                </td>
                <td>
                    <div class="asset-status-cell">
                        <x-badge :status="$asset->display_status" />
                        @if ($showConditionSub)
                            <span class="ui-cell-sub">{{ $conditionLabel }}</span>
                        @endif
                    </div>
                </td>
                <td class="ui-col-actions">
                    @php
                        // Phase 10: only the actions this asset's status allows.
                        $label = $asset->asset_code.' · '.$asset->name;
                        $openAssignment = $asset->assignments->whereNull('closed_at')->first();
                        $openRepair = $asset->maintenanceRecords->first();
                        $hasWorkflowActions = ($asset->status === 'available' && in_array($asset->condition, \App\Models\Asset::ASSIGNABLE_CONDITIONS, true) && ! $openRepair)
                            || ($canRecordReturns && $asset->status === 'assigned' && $openAssignment)
                            || ($canTransferAssets && $asset->status !== 'disposed' && in_array($asset->condition, \App\Models\Asset::ASSIGNABLE_CONDITIONS, true) && ! ($openRepair && in_array($openRepair->status, ['requested', 'in_progress'], true)))
                            || $openRepair
                            || in_array($asset->status, ['available', 'assigned'], true);
                    @endphp
                    <div class="ui-actions">
                        @if ($asset->status === 'available' && in_array($asset->condition, \App\Models\Asset::ASSIGNABLE_CONDITIONS, true) && ! $openRepair)
                            <button class="ui-btn ui-btn-primary ui-btn-sm asset-action-icon" type="button" aria-label="Assign" data-dialog-open="asset-assign" data-fill-asset_id="{{ $asset->id }}" data-fill-text-asset="{{ $label }}"><x-icon name="assignments" /></button>
                        @elseif ($canRecordReturns && $asset->status === 'assigned' && $openAssignment)
                            <button class="ui-btn ui-btn-primary ui-btn-sm asset-action-icon" type="button" aria-label="Return" data-dialog-open="asset-return" data-fill-asset_id="{{ $asset->id }}" data-fill-text-asset="{{ $label.' from '.$returnTarget }}" data-fill-hide-reason="1"><x-icon name="returns" /></button>
                        @endif
                        @if ($canTransferAssets && $asset->status !== 'disposed' && in_array($asset->condition, \App\Models\Asset::ASSIGNABLE_CONDITIONS, true) && ! ($openRepair && in_array($openRepair->status, ['requested', 'in_progress'], true)))
                            <button class="ui-btn ui-btn-secondary ui-btn-sm asset-action-icon" type="button" aria-label="Transfer" data-dialog-open="asset-transfer" data-fill-asset_id="{{ $asset->id }}" data-fill-text-asset="{{ $label }}"><x-icon name="transfers" /></button>
                        @endif
                        @if ($openRepair)
                            @php($maintenanceLabel = $openRepair->status === 'reported' ? 'Problem reported' : 'Under maintenance')
                            <a class="ui-btn ui-btn-secondary ui-btn-sm asset-action-icon is-warning" href="{{ route('operations.maintenance') }}{{ $openRepair->status === 'reported' ? '#reported' : '' }}" aria-label="{{ $maintenanceLabel }}"><x-icon :name="$openRepair->status === 'reported' ? 'alert' : 'maintenance'" /><span class="sr-only">{{ $maintenanceLabel }}</span></a>
                        @elseif (in_array($asset->status, ['available', 'assigned'], true))
                            <button class="ui-btn ui-btn-secondary ui-btn-sm asset-action-icon" type="button" aria-label="Start maintenance" data-dialog-open="asset-send" data-fill-asset_id="{{ $asset->id }}" data-fill-text-asset="{{ $label }}"><x-icon name="maintenance" /></button>
                        @endif
                        @if ($hasWorkflowActions)
                            <span class="asset-action-divider" aria-hidden="true"></span>
                        @endif
                        <a class="ui-btn ui-btn-ghost ui-btn-sm asset-action-icon" href="{{ route('operations.history', ['asset_id' => $asset->id]) }}" aria-label="History"><x-icon name="history" /></a>
                        <a class="ui-btn ui-btn-ghost ui-btn-sm asset-action-icon" href="{{ route('assets.lifecycle', $asset) }}" aria-label="Lifecycle timeline"><x-icon name="clock" /></a>
                        <button class="ui-btn ui-btn-ghost ui-btn-sm asset-action-icon" type="button" aria-label="Edit" data-dialog-open="edit-asset-{{ $asset->id }}"><x-icon name="edit" /></button>
                    </div>
                </td>
            </tr>
        @empty
            <x-table.empty colspan="6" title="No assets match these filters." message="Try a different search, or clear the filters." />
        @endforelse
    </tbody>

    <x-slot:footer>{{ $assets->links() }}</x-slot:footer>
</x-table>

{{-- Register --}}
<x-dialog-form id="register-asset" title="Register assets" :action="route('operations.assets.store')" submit="Register selected quantity" size="lg" data-next-asset-code="{{ $nextAssetCode }}" data-next-serial-number="{{ $nextSerialNumber }}">
    <div class="registration-section-title registration-section-first ui-field-full">
        <span class="registration-section-icon" aria-hidden="true"><x-icon name="purchases" /></span>
        <strong>Source</strong>
    </div>
    @php($selectedPurchase = old('_dialog') === 'register-asset' ? old('purchase_record_id') : $prefillPurchaseId)
    <x-form.field scope="register-asset" name="purchase_record_id" label="From a purchase (optional)" :wide="true" id="register-purchase">
        <select class="ui-control" id="register-purchase" name="purchase_record_id" data-purchase-picker>
            <option value="">Not from a purchase</option>
            @foreach ($purchasesToRegister as $purchase)
                <option value="{{ $purchase->id }}" @selected((string) $selectedPurchase === (string) $purchase->id)
                    data-name="{{ $purchase->itemLabel() }}" data-category="{{ $purchase->category_id }}" data-brand="{{ $purchase->brand }}"
                    data-model="{{ $purchase->model }}" data-date="{{ $purchase->purchaseMaster->received_at?->format('Y-m-d') }}" data-cost="{{ $purchase->purchase_cost }}"
                    data-supplier="{{ $purchase->purchaseMaster->supplier }}"
                    data-category-name="{{ $purchase->category?->name }}" data-reference="{{ $purchase->purchaseMaster->purchase_order_reference }}"
                    data-quantity="{{ $purchase->quantity }}" data-registered="{{ $purchase->registered_assets_count }}" data-remaining="{{ $purchase->remainingToRegister() }}">
                    {{ $purchase->itemLabel() }} · {{ $purchase->purchaseMaster->supplier }} ({{ $purchase->registered_assets_count }} of {{ $purchase->quantity }} registered)
                </option>
            @endforeach
        </select>
    </x-form.field>
    <div class="ui-field ui-field-full purchase-registration-summary" data-purchase-registration-summary hidden role="status">
        <div class="purchase-registration-heading">
            <strong>Purchase information</strong>
            <span class="purchase-readonly-badge">Linked voucher</span>
        </div>
        <div class="purchase-registration-facts">
            <div><span>Item name</span><strong data-purchase-name></strong></div>
            <div><span>Item type</span><strong data-purchase-category></strong></div>
            <div><span>Brand</span><strong data-purchase-brand></strong></div>
            <div><span>Model</span><strong data-purchase-model></strong></div>
            <div><span>Purchase date</span><strong data-purchase-date></strong></div>
            <div><span>Unit price</span><strong data-purchase-cost></strong></div>
            <div><span>Voucher / PO</span><strong data-purchase-reference></strong></div>
            <div><span>Supplier</span><strong data-purchase-supplier></strong></div>
        </div>
        <div class="purchase-registration-counts" aria-label="Purchase registration progress">
            <span class="purchase-count-pill"><span>Purchased</span><strong data-purchased-quantity>0</strong></span>
            <span class="purchase-count-pill"><span>Registered</span><strong data-registered-quantity>0</strong></span>
            <span class="purchase-count-pill is-highlight"><span>Remaining</span><strong data-remaining-quantity>0</strong></span>
        </div>
        <div class="purchase-code-preview" data-batch-code-preview hidden>
            <strong>Asset codes</strong>
            <ul data-batch-code-list></ul>
        </div>
    </div>
    <div class="ui-field-full registration-quantity-row" data-purchase-quantity-field hidden>
        <x-form.field scope="register-asset" name="registration_quantity" label="Quantity to register" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" value="1" required data-registration-quantity data-positive-int data-max="1" disabled />
    </div>

    <div class="registration-section-title ui-field-full">
        <span class="registration-section-icon" aria-hidden="true"><x-icon name="assets" /></span>
        <strong>Asset details</strong>
    </div>
    <div data-asset-code-field>
        <x-form.field scope="register-asset" name="asset_code" label="Asset code" :placeholder="'Auto: '.$nextAssetCode" maxlength="255" />
    </div>
    <div data-single-serial-field>
        <x-form.field scope="register-asset" name="serial_number" label="Serial number" :placeholder="'Auto: '.$nextSerialNumber" maxlength="255" />
    </div>
    <div data-standalone-purchase-field><x-form.field scope="register-asset" name="name" label="Asset name" placeholder="e.g. Dell Latitude 5440" required maxlength="255" /></div>
    <div data-standalone-purchase-field><x-form.field scope="register-asset" name="category_id" label="Item" type="select" :options="$categoryOptions" placeholder="Select item" required /></div>
    <div class="ui-field-full registration-brand-model" data-standalone-purchase-field>
        <x-form.brand-picker name="brand_id" :value="old('brand_id')" :brands="$brands" />
        <x-form.field scope="register-asset" name="model" label="Model" placeholder="e.g. Latitude 5440" maxlength="255" />
    </div>
    <div @class(['ui-field', 'ui-field-full', 'has-error' => old('_dialog') === 'register-asset' && $errors->hasAny(['registration_serial_numbers', 'serial_number'])]) data-batch-serial-field hidden>
        <label class="ui-label" for="register-serial-numbers">Serial numbers (one per line)</label>
        <textarea class="ui-control" id="register-serial-numbers" name="registration_serial_numbers" rows="3" maxlength="256000" disabled>{{ old('_dialog') === 'register-asset' ? old('registration_serial_numbers') : '' }}</textarea>
        @if (old('_dialog') === 'register-asset' && $errors->hasAny(['registration_serial_numbers', 'serial_number']))
            <p class="ui-error">{{ $errors->first('registration_serial_numbers') ?: $errors->first('serial_number') }}</p>
        @endif
    </div>
    <div class="ui-field ui-field-full" data-batch-unit-details hidden>
        <label class="ui-label">Individual unit details</label>
        <div class="registration-unit-list" data-unit-list></div>
    </div>
    <template id="registration-unit-template">
        <div class="registration-unit-card">
            <div class="registration-unit-head"><strong data-unit-heading></strong></div>
            <div class="registration-unit-grid">
                <div class="ui-field">
                    <label class="ui-label">Location</label>
                    <select class="ui-control" data-unit-location><option value="">No location</option>@foreach ($locationOptions as $id => $label)<option value="{{ $id }}">{{ $label }}</option>@endforeach</select>
                </div>
                <div class="ui-field">
                    <label class="ui-label">Condition</label>
                    <select class="ui-control" data-unit-condition>@foreach ($conditionOptions as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</select>
                </div>
            </div>
        </div>
    </template>

    <div class="registration-section-title ui-field-full" data-standalone-purchase-field>
        <span class="registration-section-icon" aria-hidden="true"><x-icon name="wallet" /></span>
        <strong>Purchase details</strong>
    </div>
    <div data-standalone-purchase-field><x-form.field scope="register-asset" name="purchase_date" label="Purchase date" type="date" :max="now()->toDateString()" /></div>
    <div data-standalone-purchase-field><x-form.field scope="register-asset" name="purchase_cost" label="Purchase cost" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" placeholder="Enter amount" /></div>

    <div class="registration-section-title ui-field-full">
        <span class="registration-section-icon" aria-hidden="true"><x-icon name="locations" /></span>
        <strong>Condition and storage</strong>
    </div>
    <div class="registration-storage-fields ui-field-full">
        <x-form.field scope="register-asset" name="location_id" label="Storage location" type="select" :options="$locationOptions" placeholder="No location" />
        <x-form.field scope="register-asset" name="condition" label="Condition" type="select" :options="$conditionOptions" value="good" required />
    </div>
    <div class="registration-status-note ui-field-full">
        <span>Starting status</span>
        <x-badge status="available" />
        <input type="hidden" name="status" value="available">
    </div>

    <div class="registration-section-title ui-field-full">
        <span class="registration-section-icon" aria-hidden="true"><x-icon name="edit" /></span>
        <strong>Notes</strong>
    </div>
    <x-form.field scope="register-asset" name="description" :wide="true" label="Description" type="textarea" rows="2" maxlength="300" placeholder="Optional asset specifications or details" />
    <x-form.field scope="register-asset" name="remarks" :wide="true" label="Remarks" maxlength="300" placeholder="Optional remarks" />
</x-dialog-form>

<style>
    #register-asset [hidden] { display: none !important; }
    #register-asset {
        width: min(100% - 32px, 780px);
        max-height: min(92dvh, 880px);
        overflow: hidden;
        background: var(--color-surface);
        -webkit-backdrop-filter: none;
        backdrop-filter: none;
    }
    #register-asset .ui-dialog-panel { max-height: min(92dvh, 880px); }
    #register-asset .ui-dialog-head { align-items: center; padding: var(--space-5) var(--space-6) var(--space-4); }
    #register-asset .ui-dialog-body {
        min-height: 0;
        overflow-y: auto;
        padding: var(--space-5) var(--space-6);
        overscroll-behavior: contain;
        scrollbar-width: thin;
        scrollbar-color: var(--color-border-strong) transparent;
    }
    #register-asset .ui-dialog-body::-webkit-scrollbar { width: 8px; }
    #register-asset .ui-dialog-body::-webkit-scrollbar-track { background: transparent; }
    #register-asset .ui-dialog-body::-webkit-scrollbar-thumb { border: 2px solid var(--color-surface); border-radius: 9px; background: var(--color-border-strong); }
    #register-asset .ui-dialog-body::-webkit-scrollbar-thumb:hover { background: var(--color-muted); }
    #register-asset .ui-form-grid {
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px 16px;
        align-items: start;
    }
    #register-asset .registration-section-title {
        display: flex;
        align-items: center;
        gap: var(--space-2);
        margin-top: 6px;
        padding-top: 14px;
        border-top: 1px solid var(--color-border);
    }
    #register-asset .registration-section-first {
        margin-top: 0;
        padding-top: 0;
        border-top: 0;
    }
    #register-asset .registration-section-icon {
        display: grid;
        width: 28px;
        height: 28px;
        flex: none;
        place-items: center;
        border-radius: var(--radius-md);
        color: var(--color-primary-ink);
        background: var(--color-primary-soft);
    }
    #register-asset .registration-section-icon .icon { width: 15px; height: 15px; }
    #register-asset .registration-section-title strong {
        color: var(--color-ink);
        font-size: var(--text-base);
        font-weight: 600;
        letter-spacing: -0.01em;
    }
    #register-asset .purchase-registration-summary {
        display: grid;
        gap: 14px;
        padding: 16px 18px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-lg);
        background: var(--color-surface-muted);
    }
    #register-asset .purchase-registration-heading {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 12px;
        padding-bottom: 12px;
        border-bottom: 1px solid var(--color-border);
    }
    #register-asset .purchase-registration-heading strong { color: var(--color-ink); font-size: var(--text-sm); font-weight: 600; }
    #register-asset .purchase-readonly-badge {
        flex: none;
        padding: 3px 9px;
        border: 1px solid color-mix(in srgb, var(--color-primary) 22%, transparent);
        border-radius: var(--radius-full);
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: var(--text-xs);
        font-weight: 600;
    }
    #register-asset .purchase-registration-facts {
        display: grid;
        grid-template-columns: repeat(4, minmax(0, 1fr));
        gap: 12px 16px;
    }
    #register-asset .purchase-registration-facts > div { display: grid; min-width: 0; gap: 2px; }
    #register-asset .purchase-registration-facts span { color: var(--color-muted); font-size: var(--text-xs); }
    #register-asset .purchase-registration-facts strong { overflow-wrap: anywhere; color: var(--color-ink); font-size: var(--text-sm); font-weight: 600; }
    #register-asset .purchase-registration-counts {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 10px;
        padding-top: 12px;
        border-top: 1px solid var(--color-border);
    }
    #register-asset .purchase-count-pill {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 8px;
        padding: 8px 12px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface);
        color: var(--color-muted);
        font-size: var(--text-xs);
        font-weight: 500;
    }
    #register-asset .purchase-count-pill strong { color: var(--color-ink); font-size: var(--text-base); font-weight: 700; font-variant-numeric: tabular-nums; }
    #register-asset .purchase-count-pill.is-highlight {
        border-color: color-mix(in srgb, var(--color-primary) 25%, transparent);
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
    }
    #register-asset .purchase-count-pill.is-highlight strong { color: var(--color-primary-ink); }
    #register-asset .registration-quantity-row { max-width: 240px; }
    #register-asset .registration-brand-model {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px 16px;
        align-items: start;
    }
    #register-asset .registration-brand-model .brand-picker {
        display: grid;
        gap: 6px;
    }
    #register-asset .registration-storage-fields {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 14px 16px;
        align-items: start;
    }
    #register-asset .registration-storage-fields .ui-control { min-height: 42px; height: 42px; }
    #register-asset .registration-status-note {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: var(--space-3);
        padding: 10px 14px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface-muted);
        color: var(--color-muted);
        font-size: var(--text-sm);
        font-weight: 500;
    }
    #register-asset .purchase-code-preview { display: grid; gap: 6px; padding-top: 2px; }
    #register-asset .purchase-code-preview strong { color: var(--color-muted); font-size: var(--text-xs); font-weight: 600; }
    #register-asset .purchase-code-preview ul { display: flex; flex-wrap: wrap; gap: 6px; margin: 0; padding: 0; list-style: none; }
    #register-asset .purchase-code-preview li {
        padding: 3px 8px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-sm);
        color: var(--color-ink);
        background: var(--color-surface);
        font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
        font-size: var(--text-xs);
        font-weight: 600;
    }
    #register-asset .registration-unit-list { display: grid; gap: 10px; margin-top: 6px; }
    #register-asset .registration-unit-card {
        display: grid;
        gap: 10px;
        padding: 12px 14px;
        border: 1px solid var(--color-border);
        border-radius: var(--radius-md);
        background: var(--color-surface-muted);
    }
    #register-asset .registration-unit-head strong {
        display: inline-block;
        padding: 2px 8px;
        border-radius: var(--radius-full);
        background: var(--color-surface);
        border: 1px solid var(--color-border);
        color: var(--color-ink);
        font-size: var(--text-xs);
        font-weight: 600;
    }
    #register-asset .registration-unit-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 12px;
    }
    #register-asset .ui-form-actions {
        padding: var(--space-4) var(--space-6);
        box-shadow: 0 -4px 12px rgb(16 24 40 / 0.04);
    }
    @media (max-width: 640px) {
        #register-asset { width: min(100% - 16px, 780px); max-height: calc(100dvh - 16px); }
        #register-asset .ui-dialog-panel { max-height: calc(100dvh - 16px); }
        #register-asset .ui-form-grid,
        #register-asset .registration-brand-model,
        #register-asset .registration-storage-fields,
        #register-asset .registration-unit-grid { grid-template-columns: minmax(0, 1fr); }
        #register-asset .purchase-registration-summary { padding: 14px; }
        #register-asset .purchase-registration-facts { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 10px 12px; }
        #register-asset .purchase-registration-counts { grid-template-columns: minmax(0, 1fr); }
        #register-asset .registration-quantity-row { max-width: none; }
    }
</style>

<script>
    // The chosen purchase controls the allowed quantity and per-unit serial fields.
    (() => {
        const picker = document.querySelector('[data-purchase-picker]');
        if (!picker) return;
        const form = picker.form;
        const purchaseFacts = { name: 'name', category: 'categoryName', brand: 'brand', model: 'model', date: 'date', cost: 'cost', reference: 'reference', supplier: 'supplier' };
        const purchaseFields = ['name', 'category_id', 'brand_id', 'model', 'purchase_date', 'purchase_cost'];
        const quantityField = form.elements.namedItem('registration_quantity');
        const summary = form.querySelector('[data-purchase-registration-summary]');
        const quantityWrapper = form.querySelector('[data-purchase-quantity-field]');
        const codeWrapper = form.querySelector('[data-asset-code-field]');
        const codeField = form.elements.namedItem('asset_code');
        const codePreview = form.querySelector('[data-batch-code-preview]');
        const codeList = form.querySelector('[data-batch-code-list]');
        const singleSerialWrapper = form.querySelector('[data-single-serial-field]');
        const singleSerialField = form.elements.namedItem('serial_number');
        const batchSerialWrapper = form.querySelector('[data-batch-serial-field]');
        const batchSerialField = form.elements.namedItem('registration_serial_numbers');
        const unitWrapper = form.querySelector('[data-batch-unit-details]');
        const unitList = form.querySelector('[data-unit-list]');
        const unitTemplate = document.querySelector('#registration-unit-template');

        const syncRegistrationFields = () => {
            const option = picker.selectedOptions[0];
            const hasPurchase = Boolean(option?.value);
            const remaining = hasPurchase ? Number(option.dataset.remaining) : 0;
            summary.hidden = !hasPurchase;
            form.querySelectorAll('[data-standalone-purchase-field]').forEach((wrapper) => { wrapper.hidden = hasPurchase; });
            purchaseFields.forEach((name) => { const field = form.elements.namedItem(name); if (field) field.disabled = hasPurchase; });
            quantityWrapper.hidden = !hasPurchase;
            quantityField.disabled = !hasPurchase;
            if (hasPurchase) {
                Object.entries(purchaseFacts).forEach(([label, key]) => {
                    let value = option.dataset[key] || '—';
                    if (label === 'cost' && value !== '—') value = Number(value).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                    if (label === 'date' && value !== '—') value = new Date(`${value}T00:00:00`).toLocaleDateString(undefined, { year: 'numeric', month: 'short', day: 'numeric' });
                    summary.querySelector(`[data-purchase-${label}]`).textContent = value;
                });
                summary.querySelector('[data-purchased-quantity]').textContent = option.dataset.quantity;
                summary.querySelector('[data-registered-quantity]').textContent = option.dataset.registered;
                summary.querySelector('[data-remaining-quantity]').textContent = option.dataset.remaining;
                quantityField.dataset.max = String(remaining);
                if (quantityField.value !== '' && (Number(quantityField.value) < 1 || Number(quantityField.value) > remaining)) {
                    quantityField.value = String(Math.min(Math.max(1, Number(quantityField.value || 1)), remaining));
                }
            }
            const parsedModalQty = Number(quantityField.value);
            const batch = hasPurchase && Number.isInteger(parsedModalQty) && parsedModalQty > 1;
            const single = !batch;
            codeWrapper.hidden = batch;
            codeField.disabled = batch;
            if (batch) codeField.value = '';
            codePreview.hidden = !batch;
            codePreview.style.display = batch ? 'grid' : 'none';
            codeList.replaceChildren();
            if (batch) {
                const match = (form.dataset.nextAssetCode || '').match(/^(.*?)(\d+)$/);
                if (match) {
                    const visibleCodes = Math.min(Number(quantityField.value), 5);
                    for (let index = 0; index < visibleCodes; index++) {
                        const item = document.createElement('li');
                        item.textContent = `${match[1]}${String(Number(match[2]) + index).padStart(match[2].length, '0')}`;
                        codeList.append(item);
                    }
                    const remainingCodes = Number(quantityField.value) - visibleCodes;
                    if (remainingCodes > 0) {
                        const more = document.createElement('li');
                        more.textContent = `and ${remainingCodes} more`;
                        codeList.append(more);
                    }
                }
            }
            singleSerialWrapper.hidden = !single;
            singleSerialField.disabled = !single;
            batchSerialWrapper.hidden = !batch;
            batchSerialField.disabled = !batch;
            const serialMatch = (form.dataset.nextSerialNumber || '').match(/^(.*?)(\d+)$/);
            if (serialMatch) {
                const count = Math.min(Number(quantityField.value || 1), 5);
                batchSerialField.placeholder = Array.from({ length: count }, (_, index) =>
                    `Auto: ${serialMatch[1]}${String(Number(serialMatch[2]) + index).padStart(serialMatch[2].length, '0')}`
                ).join('\n') + (Number(quantityField.value) > 5 ? '\nand more' : '');
            }
            unitWrapper.hidden = !batch;
            if (batch) {
                const count = Math.min(Number(quantityField.value || 1), remaining);
                while (unitList.children.length > count) unitList.lastElementChild.remove();
                while (unitList.children.length < count) {
                    const index = unitList.children.length;
                    const row = unitTemplate.content.firstElementChild.cloneNode(true);
                    const autoSerial = serialMatch
                        ? `${serialMatch[1]}${String(Number(serialMatch[2]) + index).padStart(serialMatch[2].length, '0')}`
                        : `SN-${index + 1}`;
                    row.querySelector('[data-unit-heading]').textContent = autoSerial;
                    row.querySelector('[data-unit-location]').name = `unit_details[${index}][location_id]`;
                    row.querySelector('[data-unit-condition]').name = `unit_details[${index}][condition]`;
                    unitList.append(row);
                }
            } else unitList.replaceChildren();
            form.dataset.confirm = hasPurchase
                ? `Register ${quantityField.value || 1} item${Number(quantityField.value || 1) === 1 ? '' : 's'} from ${option.dataset.name}? Each item will be created as a separate asset.`
                : 'Register this asset? It will be created as its own asset record.';
            form.querySelector('button[type="submit"]').textContent = hasPurchase
                ? `Register ${quantityField.value || 1} item${Number(quantityField.value || 1) === 1 ? '' : 's'}`
                : 'Register asset';
        };

        const fill = () => {
            const option = picker.selectedOptions[0];
            if (option?.value) {
                quantityField.value = '1';
            }
            syncRegistrationFields();
            if (option?.value) (Number(quantityField.value) > 1 ? batchSerialField : singleSerialField).focus();
        };
        picker.addEventListener('change', fill);
        quantityField.addEventListener('input', syncRegistrationFields);
        if (picker.value && !document.querySelector('#register-asset .has-error')) fill();
        else syncRegistrationFields();
    })();
</script>

@include('operations.partials.asset-action-dialogs', [
    'actionDialogs' => array_values(array_filter(['assign', $canRecordReturns ? 'return' : null, $canTransferAssets ? 'transfer' : null, 'send'])),
    'redirectTo' => 'assets',
    'actionEmployees' => $employees,
    'actionDepartments' => $departments,
    'actionLocations' => $locations,
    'actionTechnicians' => $technicians,
])

{{-- Import (admin) --}}
@if ($role === 'admin')
    <x-dialog-form id="import-assets" title="Import assets" :action="route('admin.assets.import.preview')" submit="Preview import" :files="true" size="sm">
        <div class="ui-field ui-field-full">
            <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('admin.assets.import-template') }}">
                <x-icon name="download" /> Download Excel template (with guide)
            </a>
        </div>
        <x-form.field scope="import-assets" name="csv_file" label="Excel (.xlsx) or CSV file" type="file" accept=".xlsx,.csv,text/csv" required :wide="true" />
    </x-dialog-form>
@endif

{{-- Edit, one dialog per row --}}
@foreach ($assets as $asset)
    @php($scope = 'edit-asset-'.$asset->id)
    <x-dialog-form :id="$scope" class="asset-edit-form" title="Edit asset" :description="$asset->asset_code.' · '.$asset->name" :action="route('operations.assets.update', ['asset' => $asset, 'list' => [...$filters, 'page' => $assets->currentPage()]])" method="PUT" size="lg">
        <div class="user-modal-section user-modal-section-first ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="assets" /></span>
            <strong>Asset details</strong>
        </div>
        <x-form.field :scope="$scope" name="asset_code" label="Asset code" :value="$asset->asset_code" required maxlength="255" />
        <x-form.field :scope="$scope" name="serial_number" label="Serial number" :value="$asset->serial_number" maxlength="255" />
        <x-form.field :scope="$scope" name="name" label="Asset name" :value="$asset->name" required maxlength="255" />
        <x-form.field :scope="$scope" name="category_id" label="Item" type="select" :options="$categoryOptions" :value="$asset->category_id" required />
        <x-form.brand-picker name="brand_id" :value="$asset->brand_id" :brands="$brands" />
        <x-form.field :scope="$scope" name="model" label="Model" :value="$asset->model" maxlength="255" />

        <div class="user-modal-section ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="wallet" /></span>
            <strong>Purchase & status</strong>
        </div>
        <x-form.field :scope="$scope" name="purchase_date" label="Purchase date" type="date" :value="$asset->purchase_date?->format('Y-m-d')" />
        <x-form.field :scope="$scope" name="purchase_cost" label="Purchase cost" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" :value="$asset->purchase_cost" placeholder="Enter amount" />
        <x-form.field :scope="$scope" name="condition" label="Condition" type="select" :options="$conditionOptions" :value="$asset->condition" />
        <div class="ui-field">
            <span class="ui-label">Current location</span>
            <p class="ui-readonly">{{ $asset->location?->name ?? 'No location' }}</p>
        </div>

        <div class="user-modal-section ui-field-full">
            <span class="user-modal-section-icon" aria-hidden="true"><x-icon name="edit" /></span>
            <strong>Notes</strong>
        </div>
        <x-form.field :scope="$scope" name="description" label="Description" :wide="true" type="textarea" rows="2" :value="$asset->description" placeholder="Optional asset specifications or details" />
        <x-form.field :scope="$scope" name="remarks" :wide="true" label="Reason for the change" maxlength="5000" placeholder="Optional reason for updating this asset" />
    </x-dialog-form>
@endforeach
