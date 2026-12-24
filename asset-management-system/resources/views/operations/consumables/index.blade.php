<x-layouts.app title="Consumable inventory">
    <div class="ui-page consumables-page">
        <x-page-header title="Consumable inventory">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.reports') }}"><x-icon name="reports" /> Reports</a>
                @if($canManage)
                    <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.import.index') }}"><x-icon name="upload" /> Import</a>
                    <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="consumable-create"><x-icon name="plus" /> Add item</button>
                @endif
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card consumables-filter-card" aria-label="Filter consumables">
            <x-filter-bar :action="route('operations.consumables.index')" :active="count(array_filter($filters)) > 0">
                <label class="ui-field">
                    <span class="ui-label">Search</span>
                    <input class="ui-control" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Item or brand">
                </label>
                <label class="ui-field">
                    <span class="ui-label">Item type</span>
                    <select class="ui-control" name="category_id">
                        <option value="">All item types</option>
                        @foreach($categories as $category)
                            <option value="{{ $category->id }}" @selected(($filters['category_id'] ?? '') == $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Stock status</span>
                    <select class="ui-control" name="stock_status">
                        <option value="">All stock</option>
                        <option value="healthy" @selected(($filters['stock_status'] ?? '') === 'healthy')>In stock</option>
                        <option value="low" @selected(($filters['stock_status'] ?? '') === 'low')>Low stock</option>
                        <option value="out" @selected(($filters['stock_status'] ?? '') === 'out')>Out of stock</option>
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Status</span>
                    <select class="ui-control" name="active">
                        <option value="">All</option>
                        <option value="1" @selected(($filters['active'] ?? '') === '1')>Active</option>
                        <option value="0" @selected(($filters['active'] ?? '') === '0')>Inactive</option>
                    </select>
                </label>
            </x-filter-bar>
        </section>

        <div class="consumables-list-heading">
            <div class="consumables-list-title">
                <h2>Consumable items</h2>
                <span class="consumables-count-pill">{{ number_format($items->total()) }}</span>
            </div>
            <div class="consumables-list-links">
                <a href="{{ route('operations.consumables.index', ['stock_status' => 'low']) }}" @class(['is-active' => ($filters['stock_status'] ?? '') === 'low'])>Low stock</a>
                <a href="{{ route('operations.consumables.index', ['stock_status' => 'out']) }}" @class(['is-active' => ($filters['stock_status'] ?? '') === 'out'])>Out of stock</a>
            </div>
        </div>

        <x-table caption="Consumable items" class="consumables-table">
            <thead>
                <tr>
                    <th>Item</th>
                    <th>Storage</th>
                    <th>Stock</th>
                    <th class="ui-col-num">Unit cost</th>
                    <th>Status</th>
                    <th class="consumables-col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($items as $item)
                    <tr class="consumables-row-{{ $item->stockStatus() }}">
                        <td>
                            <a class="ui-cell-main ui-link" href="{{ route('operations.consumables.show', $item) }}">{{ $item->name }}</a>
                            <span class="ui-cell-sub">{{ collect([$item->category?->name, $item->brand?->name])->filter()->implode(' · ') ?: '—' }}</span>
                        </td>
                        <td>
                            @if($item->storageLocation)
                                <span class="consumables-storage">{{ $item->storageLocation->name }}</span>
                            @else
                                <span class="ui-muted">—</span>
                            @endif
                        </td>
                        <td>
                            <div class="consumables-stock-line">
                                <span class="consumables-stock-count">{{ number_format($item->current_stock) }} <small>{{ $item->unit_of_measure }}</small></span>
                                <span class="consumables-status consumables-status-{{ $item->stockStatus() }}">{{ ['healthy' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'][$item->stockStatus()] }}</span>
                            </div>
                            <span class="ui-cell-sub">Min {{ number_format($item->minimum_stock) }}</span>
                        </td>
                        <td class="ui-col-num">{{ $item->unit_cost === null ? '—' : $currency.' '.number_format((float)$item->unit_cost, 0) }}</td>
                        <td><x-badge :status="$item->is_active ? 'active' : 'inactive'" /></td>
                        <td class="consumables-col-actions">
                            <div class="consumables-icon-actions">
                                @if($canManage)
                                    @if($item->is_active)
                                        <button
                                            class="consumables-icon-btn is-in"
                                            type="button"
                                            data-dialog-open="consumable-in-{{ $item->id }}"
                                            data-tooltip="Stock in"
                                            aria-label="Stock in {{ $item->name }}"
                                        >
                                            <x-icon name="download" />
                                            <span class="sr-only">Stock in</span>
                                        </button>
                                        <button
                                            class="consumables-icon-btn is-out"
                                            type="button"
                                            data-dialog-open="consumable-out-{{ $item->id }}"
                                            @disabled($item->current_stock === 0)
                                            data-tooltip="{{ $item->current_stock === 0 ? 'Out of stock' : 'Give out' }}"
                                            aria-label="Give out {{ $item->name }}"
                                        >
                                            <x-icon name="upload" />
                                            <span class="sr-only">Give out</span>
                                        </button>
                                        <button
                                            class="consumables-icon-btn"
                                            type="button"
                                            data-dialog-open="consumable-adjustment-{{ $item->id }}"
                                            data-tooltip="Adjust stock"
                                            aria-label="Adjust stock for {{ $item->name }}"
                                        >
                                            <x-icon name="transfers" />
                                            <span class="sr-only">Adjust stock</span>
                                        </button>
                                    @endif
                                    <button
                                        class="consumables-icon-btn"
                                        type="button"
                                        data-dialog-open="consumable-edit-{{ $item->id }}"
                                        data-tooltip="Edit item"
                                        aria-label="Edit {{ $item->name }}"
                                    >
                                        <x-icon name="edit" />
                                        <span class="sr-only">Edit</span>
                                    </button>
                                @endif
                                <a
                                    class="consumables-icon-btn"
                                    href="{{ route('operations.consumables.show', $item) }}"
                                    data-tooltip="View details"
                                    aria-label="View details for {{ $item->name }}"
                                >
                                    <x-icon name="eye" />
                                    <span class="sr-only">View details</span>
                                </a>
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="consumables-empty">
                            <strong>No consumable items found</strong>
                            @if($canManage && !count(array_filter($filters)))
                                <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="consumable-create"><x-icon name="plus" /> Add item</button>
                            @endif
                        </td>
                    </tr>
                @endforelse
            </tbody>
            <x-slot:footer>{{ $items->links() }}</x-slot:footer>
        </x-table>

        <section class="consumables-summary" aria-label="Inventory overview">
            <div class="consumables-section-head">
                <h2>Inventory overview</h2>
                <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('operations.consumables.reports', ['report' => 'low']) }}">Reorder list</a>
            </div>
            <div class="ui-stat-grid">
                <x-stat-card label="Consumable items" :value="number_format($totalItems)" />
                <x-stat-card label="Units in stock" :value="number_format($totalStock)" tone="info" />
                <x-stat-card label="Low stock" :value="number_format($lowStock)" tone="warning" />
                <x-stat-card label="Out of stock" :value="number_format($outOfStock)" tone="danger" />
            </div>

            <div class="consumables-overview-grid">
                <section class="ui-card consumables-value">
                    <span class="ui-hint">Known stock value</span>
                    <strong>{{ $currency }} {{ number_format($knownValue, 0) }}</strong>
                    @if($unknownValueCount)
                        <small>{{ $unknownValueCount }} items missing unit cost</small>
                    @endif
                </section>
                <section class="ui-card consumables-graph">
                    <h3>Stock by item type</h3>
                    @forelse($byCategory as $name => $quantity)
                        <div class="consumables-bar">
                            <span>{{ $name }}</span>
                            <div><i style="width: {{ $totalStock ? round($quantity / $totalStock * 100) : 0 }}%"></i></div>
                            <b>{{ number_format($quantity) }}</b>
                        </div>
                    @empty
                        <p class="ui-muted">No stock recorded yet.</p>
                    @endforelse
                </section>
                <section class="ui-card consumables-graph">
                    <h3>Stock status</h3>
                    @foreach(['healthy' => ['In stock', $totalItems - $lowStock], 'low' => ['Low stock', $lowStock - $outOfStock], 'out' => ['Out of stock', $outOfStock]] as $status => $group)
                        <div class="consumables-bar">
                            <span>{{ $group[0] }}</span>
                            <div><i class="consumables-bar-{{ $status }}" style="width: {{ $totalItems ? round($group[1] / $totalItems * 100) : 0 }}%"></i></div>
                            <b>{{ $group[1] }}</b>
                        </div>
                    @endforeach
                </section>
            </div>

            <section class="ui-card consumables-graph consumables-movement">
                <div class="consumables-card-head">
                    <h3>Monthly stock movement</h3>
                    <div class="consumables-legend">
                        <span class="is-in">Received ({{ $recentIn }})</span>
                        <span class="is-out">Given out ({{ $recentOut }})</span>
                    </div>
                </div>
                @php($maxMovement = max(1, $monthly->max(fn($month) => max($month['in'], $month['out']))))
                @foreach($monthly as $month)
                    <div class="consumables-month">
                        <span>{{ $month['label'] }}</span>
                        <div class="consumables-month-bars">
                            <i style="width: {{ round($month['in'] / $maxMovement * 100) }}%"></i>
                            <i style="width: {{ round($month['out'] / $maxMovement * 100) }}%"></i>
                        </div>
                        <b>+{{ number_format($month['in']) }} / −{{ number_format($month['out']) }}</b>
                    </div>
                @endforeach
            </section>
        </section>

        <section class="ui-card consumables-recent" aria-labelledby="recent-stock-title">
            <header class="consumables-recent-head">
                <h2 id="recent-stock-title">Recent transactions</h2>
                <a class="ui-btn ui-btn-secondary ui-btn-sm" href="{{ route('operations.consumables.reports') }}">View all reports <span aria-hidden="true">↗</span></a>
            </header>
            <div class="consumables-activity-list">
                @forelse($recent as $tx)
                    @php($activityTone = $tx->type === 'in' ? 'in' : ($tx->type === 'out' ? 'out' : 'adjustment'))
                    <article class="consumables-activity-row">
                        <span class="consumables-activity-icon consumables-activity-icon-{{ $activityTone }}" aria-hidden="true">{{ $tx->type === 'in' ? '+' : ($tx->type === 'out' ? '−' : '±') }}</span>
                        <div class="consumables-activity-main">
                            @if($tx->item)<a href="{{ route('operations.consumables.show', $tx->item) }}">{{ $tx->item->name }}</a>@else<strong>Former item</strong>@endif
                            <span>{{ ['in' => 'Stock received', 'out' => 'Given out', 'adjustment' => 'Stock adjusted'][$tx->type] ?? str($tx->type)->headline() }}
                                @if($tx->supplier) · {{ $tx->supplier }}
                                @elseif($tx->recipientEmployee) · {{ trim($tx->recipientEmployee->first_name.' '.$tx->recipientEmployee->last_name) }}
                                @elseif($tx->recipientLocation) · {{ $tx->recipientLocation->name }}
                                @elseif($tx->reason) · {{ str($tx->reason)->headline() }}
                                @endif
                            </span>
                        </div>
                        <div class="consumables-activity-date">
                            <time datetime="{{ $tx->occurred_at->toDateString() }}">{{ $tx->occurred_at->format('M j, Y') }}</time>
                            <span>by {{ $tx->recordedBy?->name ?? 'Former user' }}</span>
                        </div>
                        <div class="consumables-activity-amount">
                            <strong class="consumables-activity-change consumables-activity-change-{{ $activityTone }}">{{ $tx->quantity_change > 0 ? '+' : '' }}{{ number_format($tx->quantity_change) }}</strong>
                            <span>{{ number_format($tx->previous_stock) }} → {{ number_format($tx->new_stock) }} in stock</span>
                        </div>
                    </article>
                @empty
                    <div class="consumables-activity-empty">
                        <span aria-hidden="true">↗</span>
                        <strong>No stock activity yet</strong>
                    </div>
                @endforelse
            </div>
        </section>
    </div>

    @if($canManage)
        <x-dialog-form id="consumable-create" class="consumable-modal-form" title="Add consumable item" :action="route('operations.consumables.store')" submit="Create item" size="lg">
            <input type="hidden" name="purchase" value="{{ request('purchase') }}">
            <div class="ui-field">
                <div class="consumable-label-row">
                    <label class="ui-label" for="consumable-create-item_id">Item <span class="ui-required">*</span></label>
                    <a class="consumable-inline-link" href="{{ route('operations.categories') }}">Manage items ↗</a>
                </div>
                <select class="ui-control" id="consumable-create-item_id" name="item_id" required>
                    <option value="">Select item</option>
                    @foreach($categories as $category)
                        <option value="{{ $category->id }}" @selected((string) (old('_dialog') === 'consumable-create' ? old('item_id') : request('item_id')) === (string) $category->id)>{{ $category->name }}</option>
                    @endforeach
                </select>
                @if(old('_dialog') === 'consumable-create' && $errors->has('item_id'))<p class="ui-error">{{ $errors->first('item_id') }}</p>@endif
            </div>
            <x-form.field scope="consumable-create" name="brand_id" label="Brand" :value="request('brand_id')" type="select" :options="$brands->pluck('name', 'id')->all()" placeholder="No brand" />
            <x-form.field scope="consumable-create" name="unit_of_measure" label="Unit of measurement" placeholder="piece, box, pack..." required />
            <x-form.field scope="consumable-create" name="minimum_stock" label="Minimum stock" type="number" min="0" :value="0" required />
            <x-form.field scope="consumable-create" name="unit_cost" label="Initial unit cost" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" placeholder="Enter amount" />
            <x-form.field scope="consumable-create" name="storage_location_id" label="Storage location" type="select" :options="$locations->pluck('name', 'id')->all()" placeholder="Select location" />
            <x-form.field scope="consumable-create" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" :wide="true" />
        </x-dialog-form>
        @foreach($items as $item)
            <x-dialog-form :id="'consumable-edit-'.$item->id" class="consumable-modal-form" title="Edit item" :action="route('operations.consumables.update', $item)" method="PUT" size="lg">
                <div class="consumable-modal-banner ui-field-full">
                    <span class="consumable-modal-banner-icon" aria-hidden="true"><x-icon name="edit" /></span>
                    <div class="consumable-modal-banner-meta">
                        <span>Consumable item</span>
                        <strong>{{ $item->name }}</strong>
                    </div>
                    <span class="consumable-modal-stock-pill">{{ number_format($item->current_stock) }} {{ $item->unit_of_measure }}</span>
                </div>
                <x-form.field :scope="'consumable-edit-'.$item->id" name="item_id" label="Item" type="select" :options="$categories->pluck('name', 'id')->all()" :value="$item->item_id" required />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="brand_id" label="Brand" type="select" :options="$brands->pluck('name', 'id')->all()" :value="$item->brand_id" placeholder="No brand" />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="unit_of_measure" label="Unit of measurement" :value="$item->unit_of_measure" required />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="minimum_stock" label="Minimum stock" type="number" min="0" :value="$item->minimum_stock" required />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="unit_cost" label="Known unit cost" type="text" inputmode="decimal" autocomplete="off" data-positive-decimal data-max="9999999999.99" :value="$item->unit_cost" placeholder="Enter amount" />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="storage_location_id" label="Storage location" type="select" :options="$locations->pluck('name', 'id')->all()" :value="$item->storage_location_id" placeholder="No location" />
                <x-form.field :scope="'consumable-edit-'.$item->id" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" :value="$item->description" :wide="true" />
            </x-dialog-form>
            @if($item->is_active)
                @php($matchingPurchaseOptions = $purchaseLines->filter(fn ($line) => $line->category_id === $item->item_id && $line->brand_id === $item->brand_id)->mapWithKeys(fn ($line) => [$line->id => 'Purchase #'.$line->purchase_master_id.' · '.($line->purchaseMaster->purchase_order_reference ?: 'No voucher').' · '.$line->purchaseMaster->supplier.' ('.$line->remainingToRegister().' left @ '.number_format((float) $line->purchase_cost, 0).')'])->all())
                <x-dialog-form :id="'consumable-in-'.$item->id" class="consumable-modal-form" title="Stock in" :action="route('operations.consumables.transact', $item)" submit="Record stock in" size="lg">
                    <input type="hidden" name="type" value="in">
                    <div class="consumable-modal-banner is-in ui-field-full">
                        <span class="consumable-modal-banner-icon" aria-hidden="true"><x-icon name="download" /></span>
                        <div class="consumable-modal-banner-meta">
                            <span>Receiving stock for</span>
                            <strong>{{ $item->name }}</strong>
                        </div>
                        <span class="consumable-modal-stock-pill">{{ number_format($item->current_stock) }} {{ $item->unit_of_measure }} in stock</span>
                    </div>
                    <div class="ui-field ui-field-full">
                        <div class="consumable-label-row">
                            <label class="ui-label" for="consumable-in-{{ $item->id }}-purchase_record_id">Purchase item to receive <span class="ui-required">*</span></label>
                            <a class="consumable-inline-link" href="{{ route('operations.purchases') }}">+ Record a purchase</a>
                        </div>
                        <select class="ui-control" id="consumable-in-{{ $item->id }}-purchase_record_id" name="purchase_record_id" required>
                            <option value="">Select a recorded consumable purchase</option>
                            @foreach($matchingPurchaseOptions as $lineId => $lineLabel)
                                <option value="{{ $lineId }}" @selected((string) (old('_dialog') === 'consumable-in-'.$item->id ? old('purchase_record_id') : request('purchase')) === (string) $lineId)>{{ $lineLabel }}</option>
                            @endforeach
                        </select>
                        @if(old('_dialog') === 'consumable-in-'.$item->id && $errors->has('purchase_record_id'))<p class="ui-error">{{ $errors->first('purchase_record_id') }}</p>@endif
                    </div>
                    <x-form.field :scope="'consumable-in-'.$item->id" name="quantity" label="Quantity received" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int data-max="100000000" placeholder="Min 1" data-stock-quantity required />
                    <x-form.field :scope="'consumable-in-'.$item->id" name="occurred_at" label="Received date" type="date" :value="now()->toDateString()" required />
                    <x-form.field :scope="'consumable-in-'.$item->id" name="storage_location_id" label="Storage location" type="select" :options="$locations->pluck('name', 'id')->all()" :value="$item->storage_location_id" placeholder="No location" />
                    <x-form.field :scope="'consumable-in-'.$item->id" name="notes" label="Notes" placeholder="Optional delivery notes" />
                    <div class="ui-field ui-field-full consumables-preview" data-stock-preview data-current-stock="{{ $item->current_stock }}" aria-live="polite">Enter a quantity to preview the new balance.</div>
                </x-dialog-form>
                <x-dialog-form :id="'consumable-out-'.$item->id" class="consumable-modal-form" title="Give out" :action="route('operations.consumables.transact', $item)" submit="Give out stock" size="lg">
                    <input type="hidden" name="type" value="out">
                    <div class="consumable-modal-banner is-out ui-field-full">
                        <span class="consumable-modal-banner-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <div class="consumable-modal-banner-meta">
                            <span>Issuing stock for</span>
                            <strong>{{ $item->name }}</strong>
                        </div>
                        <span class="consumable-modal-stock-pill">{{ number_format($item->current_stock) }} {{ $item->unit_of_measure }} available</span>
                    </div>
                    <x-form.field :scope="'consumable-out-'.$item->id" name="quantity" label="Quantity to give" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int :data-max="$item->current_stock" placeholder="Min 1" data-stock-quantity required />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="recipient_type" label="Give to" type="select" :options="['employee' => 'Employee', 'location' => 'Location']" data-consumable-recipient required />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="recipient_employee_id" label="Employee" type="select" :options="$employees->mapWithKeys(fn($employee) => [$employee->id => trim($employee->first_name.' '.$employee->last_name)])->all()" placeholder="Select employee" :wide="true" />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="recipient_location_id" label="Location" type="select" :options="$locations->pluck('name', 'id')->all()" placeholder="Select location" />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="recipient_manager_user_id" label="Manager to notify" type="select" :options="$managers->pluck('name', 'id')->all()" placeholder="Select Manager" />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="purpose" label="Purpose" placeholder="e.g. Office use" required />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="occurred_at" label="Date given" type="date" :value="now()->toDateString()" required />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="reference" label="Reference" placeholder="Optional ref" />
                    <x-form.field :scope="'consumable-out-'.$item->id" name="notes" label="Notes" placeholder="Optional notes" />
                    <div class="ui-field ui-field-full consumables-preview" data-stock-preview data-current-stock="{{ $item->current_stock }}" aria-live="polite">Enter a quantity to preview the remaining stock.</div>
                </x-dialog-form>
                <x-dialog-form :id="'consumable-adjustment-'.$item->id" class="consumable-modal-form" title="Adjust stock" :action="route('operations.consumables.transact', $item)" submit="Record adjustment" size="lg">
                    <input type="hidden" name="type" value="adjustment">
                    <div class="consumable-modal-banner is-adjust ui-field-full">
                        <span class="consumable-modal-banner-icon" aria-hidden="true"><x-icon name="transfers" /></span>
                        <div class="consumable-modal-banner-meta">
                            <span>Adjusting stock for</span>
                            <strong>{{ $item->name }}</strong>
                        </div>
                        <span class="consumable-modal-stock-pill">{{ number_format($item->current_stock) }} {{ $item->unit_of_measure }} in stock</span>
                    </div>
                    <div class="consumable-modal-trio ui-field-full">
                        <x-form.field :scope="'consumable-adjustment-'.$item->id" name="direction" label="Direction" type="select" :options="['decrease' => 'Decrease stock', 'increase' => 'Increase stock']" data-stock-direction required />
                        <x-form.field :scope="'consumable-adjustment-'.$item->id" name="quantity" label="Quantity" type="text" inputmode="numeric" pattern="[1-9][0-9]*" autocomplete="off" data-positive-int data-max="100000000" placeholder="Min 1" data-stock-quantity required />
                        <x-form.field :scope="'consumable-adjustment-'.$item->id" name="reason" label="Reason" type="select" :options="['damaged' => 'Damaged', 'lost' => 'Lost', 'count_correction' => 'Stock count correction', 'expired' => 'Expired', 'other' => 'Other approved adjustment']" required />
                    </div>
                    <x-form.field :scope="'consumable-adjustment-'.$item->id" name="reference" label="Reference" placeholder="Optional ref" />
                    <x-form.field :scope="'consumable-adjustment-'.$item->id" name="occurred_at" label="Adjustment date" type="date" :value="now()->toDateString()" required />
                    <x-form.field :scope="'consumable-adjustment-'.$item->id" name="notes" label="Explanation" type="textarea" rows="2" placeholder="Explain the reason for this adjustment" :wide="true" required />
                    <div class="ui-field ui-field-full consumables-preview" data-stock-preview data-current-stock="{{ $item->current_stock }}" aria-live="polite">Enter a quantity to preview the corrected balance.</div>
                </x-dialog-form>
            @endif
        @endforeach
    @endif

    <script>
        document.querySelectorAll('[data-stock-preview]').forEach((preview) => {
            const form = preview.closest('form');
            const quantity = form?.querySelector('[data-stock-quantity]');
            const direction = form?.querySelector('[data-stock-direction]');
            const type = form?.querySelector('[name="type"]')?.value;
            const current = Number(preview.dataset.currentStock);
            const submit = form?.querySelector('[type="submit"]');
            const update = () => {
                const amount = Number(quantity?.value);
                if (!quantity?.value || !Number.isInteger(amount) || amount < 1) {
                    preview.textContent = 'Enter a quantity to preview the new balance.';
                    preview.classList.remove('is-error');
                    if (submit) submit.disabled = false;
                    return;
                }
                const decrease = type === 'out' || (type === 'adjustment' && direction?.value === 'decrease');
                const next = current + (decrease ? -amount : amount);
                const invalid = next < 0;
                preview.textContent = invalid
                    ? `Only ${current.toLocaleString()} units are available. Reduce the quantity.`
                    : `Stock after saving: ${current.toLocaleString()} → ${next.toLocaleString()} units`;
                preview.classList.toggle('is-error', invalid);
                if (submit) submit.disabled = invalid;
            };
            quantity?.addEventListener('input', update);
            direction?.addEventListener('change', update);
            update();
        });
        document.querySelectorAll('[data-consumable-recipient]').forEach((selector) => {
            const form = selector.closest('form');
            const employee = form?.querySelector('[name="recipient_employee_id"]');
            const location = form?.querySelector('[name="recipient_location_id"]');
            const manager = form?.querySelector('[name="recipient_manager_user_id"]');
            const update = () => {
                for (const [control, visible] of [[employee, selector.value === 'employee'], [location, selector.value === 'location'], [manager, selector.value === 'location']]) {
                    if (!control) continue;
                    control.closest('.ui-field').hidden = !visible;
                    control.disabled = !visible;
                    control.required = visible;
                }
            };
            selector.addEventListener('change', update);
            update();
        });
    </script>

    <style>
        .consumables-page { gap: 14px; }
        .consumables-page .ui-page-header { margin-bottom: 0 !important; }
        .consumables-page .ui-page-title { line-height: 1.2; }
        .consumables-list-heading {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
            margin: 2px 0 -4px;
        }
        .consumables-list-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .consumables-list-title h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 1.12rem;
            letter-spacing: -0.02em;
        }
        .consumables-count-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.76rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .consumables-list-links {
            display: flex;
            gap: 8px;
            flex-wrap: wrap;
        }
        .consumables-list-links a {
            padding: 6px 12px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            color: var(--color-muted);
            background: var(--color-surface);
            font-size: 0.78rem;
            font-weight: 600;
            text-decoration: none;
            transition: border-color 0.15s ease, color 0.15s ease, background 0.15s ease;
        }
        .consumables-list-links a:hover,
        .consumables-list-links a.is-active {
            border-color: var(--color-primary);
            color: var(--color-primary-ink);
            background: var(--color-primary-soft);
        }

        /* Table */
        .consumables-table { border-radius: 14px; }
        .consumables-table .ui-table { min-width: 0; width: 100%; }
        .consumables-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .consumables-table .ui-table th,
        .consumables-table .ui-table td { padding: 12px 14px; }
        .consumables-table .ui-table tbody tr:hover td { background: color-mix(in srgb, var(--color-primary-soft) 55%, var(--color-surface)); }
        .consumables-table .consumables-row-low td:first-child { box-shadow: inset 3px 0 var(--color-warning); }
        .consumables-table .consumables-row-out td:first-child { box-shadow: inset 3px 0 var(--color-danger); }
        .consumables-table .ui-cell-main { font-weight: 650; }
        .consumables-storage { font-weight: 500; color: var(--color-ink); }
        .consumables-stock-line {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .consumables-stock-count {
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--color-ink);
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .consumables-stock-count small {
            color: var(--color-muted);
            font-size: 0.76rem;
            font-weight: 500;
        }
        .consumables-status {
            display: inline-flex;
            align-items: center;
            border-radius: 999px;
            padding: 2px 8px;
            font-size: 0.72rem;
            font-weight: 650;
            white-space: nowrap;
        }
        .consumables-status-healthy { background: var(--color-success-soft); color: var(--color-success); }
        .consumables-status-low { background: var(--color-warning-soft); color: var(--color-warning); }
        .consumables-status-out { background: var(--color-danger-soft); color: var(--color-danger); }

        /* Left-aligned icon actions with hover tooltips */
        .consumables-col-actions { text-align: left !important; width: 1%; white-space: nowrap; }
        .consumables-icon-actions {
            display: flex;
            align-items: center;
            gap: 5px;
            flex-wrap: nowrap;
        }
        .consumables-icon-btn {
            position: relative;
            display: inline-grid;
            place-items: center;
            width: 32px;
            height: 32px;
            padding: 0;
            border: 1px solid var(--color-border);
            border-radius: 8px;
            background: var(--color-surface);
            color: var(--color-muted);
            text-decoration: none;
            cursor: pointer;
            transition: background-color 0.14s ease, border-color 0.14s ease, color 0.14s ease, transform 0.1s ease;
        }
        .consumables-icon-btn .icon { width: 15px; height: 15px; }
        .consumables-icon-btn:hover:not(:disabled) {
            border-color: var(--color-primary);
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
        }
        .consumables-icon-btn.is-in {
            border-color: color-mix(in srgb, var(--color-success) 32%, var(--color-border));
            background: var(--color-success-soft);
            color: var(--color-success);
        }
        .consumables-icon-btn.is-in:hover:not(:disabled) {
            border-color: var(--color-success);
            background: color-mix(in srgb, var(--color-success) 18%, var(--color-surface));
            color: var(--color-success);
        }
        .consumables-icon-btn.is-out {
            border-color: color-mix(in srgb, var(--color-warning) 32%, var(--color-border));
            background: var(--color-warning-soft);
            color: var(--color-warning);
        }
        .consumables-icon-btn.is-out:hover:not(:disabled) {
            border-color: var(--color-warning);
            background: color-mix(in srgb, var(--color-warning) 18%, var(--color-surface));
            color: var(--color-warning);
        }
        .consumables-icon-btn:disabled {
            opacity: 0.42;
            cursor: not-allowed;
        }
        .consumables-icon-btn[data-tooltip]::after {
            content: attr(data-tooltip);
            display: none;
            position: absolute;
            bottom: calc(100% + 7px);
            left: 50%;
            transform: translateX(-50%);
            padding: 4px 8px;
            border-radius: 6px;
            background: #0f172a;
            color: #ffffff;
            font-size: 11px;
            font-weight: 600;
            line-height: 1.2;
            white-space: nowrap;
            pointer-events: none;
            z-index: 30;
        }
        .consumables-icon-btn:last-child[data-tooltip]::after {
            left: auto;
            right: 0;
            transform: none;
        }
        .consumables-icon-btn[data-tooltip]:hover::after,
        .consumables-icon-btn[data-tooltip]:focus-visible::after {
            display: block;
        }

        .consumables-empty {
            text-align: center;
            padding: 36px 16px !important;
        }
        .consumables-empty strong {
            display: block;
            margin-bottom: 10px;
        }

        /* Overview section */
        .consumables-summary { margin-top: 28px; }
        .consumables-section-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }
        .consumables-section-head h2 {
            margin: 0;
            font-size: 1.12rem;
            letter-spacing: -0.02em;
        }
        .consumables-summary .ui-stat-grid { margin-bottom: 16px; }
        .consumables-overview-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 16px;
            margin-bottom: 16px;
        }
        .consumables-overview-grid .ui-card,
        .consumables-movement {
            padding: 20px;
            border-radius: 14px;
        }
        .consumables-value {
            display: flex;
            flex-direction: column;
            justify-content: center;
            gap: 6px;
        }
        .consumables-value strong {
            font-size: 1.48rem;
            letter-spacing: -0.02em;
            font-variant-numeric: tabular-nums;
            color: var(--color-ink);
        }
        .consumables-value small { color: var(--color-muted); }
        .consumables-graph h3 {
            margin: 0 0 12px;
            font-size: 0.95rem;
            color: var(--color-ink);
        }
        .consumables-card-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-wrap: wrap;
            margin-bottom: 12px;
        }
        .consumables-card-head h3 { margin: 0; }
        .consumables-legend {
            display: flex;
            align-items: center;
            gap: 14px;
            font-size: 0.78rem;
            font-weight: 600;
            color: var(--color-muted);
        }
        .consumables-legend span {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .consumables-legend span::before {
            content: '';
            width: 8px;
            height: 8px;
            border-radius: 999px;
        }
        .consumables-legend .is-in::before { background: #17875c; }
        .consumables-legend .is-out::before { background: #d48a2c; }
        .consumables-bar,
        .consumables-month {
            display: grid;
            grid-template-columns: 108px 1fr 48px;
            align-items: center;
            gap: 10px;
            margin: 8px 0;
            font-size: 0.82rem;
        }
        .consumables-bar > div {
            height: 8px;
            border-radius: 999px;
            background: #e5eaf3;
            overflow: hidden;
        }
        .consumables-bar i { display: block; height: 100%; border-radius: inherit; background: #4569db; }
        .consumables-bar .consumables-bar-healthy { background: #16835a; }
        .consumables-bar .consumables-bar-low { background: #d78a19; }
        .consumables-bar .consumables-bar-out { background: #c84a4a; }
        .consumables-bar b,
        .consumables-month b {
            text-align: right;
            font-variant-numeric: tabular-nums;
            color: var(--color-ink);
        }
        .consumables-month { grid-template-columns: 74px 1fr 96px; }
        .consumables-month-bars { display: grid; gap: 3px; }
        .consumables-month-bars i { height: 6px; border-radius: 999px; background: #17875c; }
        .consumables-month-bars i:last-child { background: #d48a2c; }

        /* Recent transactions */
        .consumables-recent {
            padding: 0;
            margin-top: 20px;
            overflow: hidden;
            border-radius: 14px;
        }
        .consumables-recent-head {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 16px;
            padding: 16px 22px;
            border-bottom: 1px solid var(--color-border);
            background: var(--color-surface-muted);
        }
        .consumables-recent-head h2 {
            margin: 0;
            font-size: 1.02rem;
            letter-spacing: -0.01em;
        }
        .consumables-activity-row {
            display: grid;
            grid-template-columns: 38px minmax(170px, 1fr) minmax(145px, auto) minmax(112px, auto);
            align-items: center;
            gap: 14px;
            padding: 13px 22px;
            border-bottom: 1px solid var(--color-border);
        }
        .consumables-activity-row:last-child { border-bottom: 0; }
        .consumables-activity-row:hover { background: color-mix(in srgb, var(--color-primary-soft) 45%, var(--color-surface)); }
        .consumables-activity-icon {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            border-radius: 10px;
            font-size: 1.15rem;
            font-weight: 700;
        }
        .consumables-activity-icon-in { color: #16805a; background: #e4f5ed; }
        .consumables-activity-icon-out { color: #c56c22; background: #fff0df; }
        .consumables-activity-icon-adjustment { color: #4266cb; background: #eaf0ff; }
        .consumables-activity-main,
        .consumables-activity-date,
        .consumables-activity-amount { display: grid; gap: 3px; min-width: 0; }
        .consumables-activity-main a,
        .consumables-activity-main strong {
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
            color: var(--color-ink);
            font-size: 0.9rem;
            font-weight: 650;
            text-decoration: none;
        }
        .consumables-activity-main a:hover { color: var(--color-primary); text-decoration: underline; }
        .consumables-activity-main span,
        .consumables-activity-date span,
        .consumables-activity-amount span { color: var(--color-muted); font-size: 0.78rem; }
        .consumables-activity-main span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .consumables-activity-date time { font-size: 0.82rem; font-weight: 600; white-space: nowrap; }
        .consumables-activity-amount { text-align: right; justify-items: end; }
        .consumables-activity-change {
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.82rem;
            font-weight: 750;
            font-variant-numeric: tabular-nums;
        }
        .consumables-activity-change-in { color: #137047; background: #e4f5ed; }
        .consumables-activity-change-out { color: #a75314; background: #fff0df; }
        .consumables-activity-change-adjustment { color: #365cba; background: #eaf0ff; }
        .consumables-activity-empty {
            display: grid;
            justify-items: center;
            gap: 6px;
            padding: 32px 20px;
            text-align: center;
        }
        .consumables-activity-empty > span { font-size: 1.4rem; color: var(--color-primary); }
        .consumables-preview {
            padding: 10px 13px;
            border: 1px solid #b7e4cf;
            border-radius: 10px;
            background: #edf8f3;
            color: #11684a;
            font-weight: 650;
            font-size: 0.83rem;
        }
        .consumables-preview.is-error {
            border-color: #f5c2bc;
            background: #fff1ef;
            color: #a43628;
        }

        /* Consumable modal forms (Stock in, Give out, Adjust stock, Add/Edit item) */
        dialog.ui-dialog:has(.consumable-modal-form) {
            width: min(100% - 32px, 650px);
            max-height: min(94dvh, 780px);
        }
        dialog.ui-dialog:has(.consumable-modal-form) .ui-dialog-head {
            padding: var(--space-4) var(--space-5);
        }
        dialog.ui-dialog:has(.consumable-modal-form) .ui-dialog-body {
            padding: var(--space-4) var(--space-5);
            overflow-x: hidden;
            overflow-y: auto;
        }
        dialog.ui-dialog:has(.consumable-modal-form) .ui-dialog-body > form > .ui-form-actions {
            bottom: calc(-1 * var(--space-4));
            margin: var(--space-4) calc(-1 * var(--space-5)) calc(-1 * var(--space-4));
            padding: var(--space-3) var(--space-5);
        }
        .consumable-modal-form {
            width: 100%;
        }
        .consumable-modal-form .ui-form-grid {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px 14px;
            align-items: start;
        }
        .consumable-modal-trio {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 12px 14px;
            align-items: start;
        }
        .consumable-label-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .consumable-inline-link {
            color: var(--color-primary);
            font-size: 0.78rem;
            font-weight: 600;
            text-decoration: none;
            white-space: nowrap;
        }
        .consumable-inline-link:hover {
            text-decoration: underline;
        }
        .consumable-modal-banner {
            display: flex;
            align-items: center;
            gap: 12px;
            padding: 10px 13px;
            border: 1px solid color-mix(in srgb, var(--color-primary) 16%, var(--color-border));
            border-radius: var(--radius-md);
            background: linear-gradient(
                135deg,
                color-mix(in srgb, var(--color-primary-soft) 55%, var(--color-surface)) 0%,
                var(--color-surface-muted) 100%
            );
        }
        .consumable-modal-banner.is-in {
            border-color: color-mix(in srgb, #16835a 22%, var(--color-border));
            background: linear-gradient(135deg, #ecfdf5 0%, var(--color-surface-muted) 100%);
        }
        .consumable-modal-banner.is-out {
            border-color: color-mix(in srgb, #d97706 24%, var(--color-border));
            background: linear-gradient(135deg, #fffbeb 0%, var(--color-surface-muted) 100%);
        }
        .consumable-modal-banner-icon {
            display: grid;
            place-items: center;
            width: 36px;
            height: 36px;
            flex: none;
            border-radius: var(--radius-md);
            background: var(--color-surface);
            border: 1px solid var(--color-border);
            color: var(--color-primary-ink);
        }
        .consumable-modal-banner.is-in .consumable-modal-banner-icon { color: #047857; }
        .consumable-modal-banner.is-out .consumable-modal-banner-icon { color: #b45309; }
        .consumable-modal-banner-icon .icon { width: 17px; height: 17px; }
        .consumable-modal-banner-meta {
            display: grid;
            gap: 1px;
            min-width: 0;
            flex: 1;
        }
        .consumable-modal-banner-meta span {
            color: var(--color-subtle);
            font-size: 11px;
            font-weight: 600;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .consumable-modal-banner-meta strong {
            color: var(--color-ink);
            font-size: var(--text-sm);
            font-weight: 650;
            overflow: hidden;
            text-overflow: ellipsis;
            white-space: nowrap;
        }
        .consumable-modal-stock-pill {
            flex: none;
            padding: 4px 10px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface);
            color: var(--color-ink);
            font-size: 0.76rem;
            font-weight: 650;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }

        @media (max-width: 1020px) {
            .consumables-overview-grid { grid-template-columns: 1fr; }
        }
        @media (max-width: 640px) {
            .consumable-modal-form .ui-form-grid,
            .consumable-modal-trio {
                grid-template-columns: minmax(0, 1fr);
            }
            .consumable-modal-banner {
                flex-wrap: wrap;
            }
        }
        @media (max-width: 760px) {
            .consumables-recent-head { padding: 14px 18px; }
            .consumables-activity-row {
                grid-template-columns: 36px minmax(0, 1fr) auto;
                gap: 10px;
                padding: 12px 18px;
            }
            .consumables-activity-date { grid-column: 2; grid-row: 2; }
            .consumables-activity-amount { grid-column: 3; grid-row: 1 / span 2; }
            .consumables-activity-main span { white-space: normal; }
        }
    </style>
</x-layouts.app>
