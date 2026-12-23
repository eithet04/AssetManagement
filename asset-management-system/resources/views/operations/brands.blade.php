@php
    $isAdmin = auth()->user()->role?->slug === \App\Models\User::ROLE_ADMIN;
    $hasFilters = filled($selectedBrandId) || ($status && $status !== 'all');
@endphp

<x-layouts.app title="Brands">
    <div class="ui-page catalog-page">
        <x-page-header title="Brands">
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-brand"><x-icon name="plus" /> Add brand</button>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card catalog-filter-card" aria-label="Filter brands">
            <x-filter-bar :action="route('operations.brands')" :active="$hasFilters">
                <x-form.field name="brand_id" id="brand-search" label="Brand" type="select" :options="$brandOptions" :value="$selectedBrandId" placeholder="All brands" data-searchable data-display-selected data-search-label="Search brands" />
                <div class="ui-field">
                    <label class="ui-label" for="brand-status">Status</label>
                    <select class="ui-control" id="brand-status" name="status">
                        <option value="all">All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                    </select>
                </div>
            </x-filter-bar>
        </section>

        <x-table caption="Brand master" class="catalog-table brands-table">
            <thead>
                <tr>
                    <th>Brand</th>
                    <th>Status</th>
                    <th class="ui-col-num">Assets</th>
                    <th class="ui-col-num">Registered asset cost ({{ $currency }})</th>
                    <th class="ui-col-num">Purchase lines</th>
                    <th class="ui-col-num">Purchase order total ({{ $currency }})</th>
                    <th>Created</th>
                    @if ($isAdmin)
                        <th class="catalog-col-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($brands as $brand)
                    <tr>
                        <td>
                            <span class="ui-cell-main">{{ $brand->name }}</span>
                            @if ($brand->description)
                                <span class="ui-cell-sub">{{ $brand->description }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$brand->is_active ? 'success' : 'neutral'">{{ $brand->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="ui-col-num">
                            @if ($brand->assets_count > 0)
                                <span class="catalog-count-pill is-primary">{{ number_format($brand->assets_count) }}</span>
                            @else
                                <span class="catalog-zero">0</span>
                            @endif
                        </td>
                        <td class="ui-col-num catalog-num">{{ $brand->registered_asset_cost === null ? '—' : number_format((float) $brand->registered_asset_cost, 2) }}</td>
                        <td class="ui-col-num">
                            <span class="catalog-num">{{ $brand->purchase_items_count }} {{ \Illuminate\Support\Str::plural('line', $brand->purchase_items_count) }}</span>
                            <span class="ui-cell-sub">{{ number_format((int) $brand->purchased_units) }} units</span>
                            @if ($brand->purchase_items_count)
                                <a class="ui-cell-sub ui-link" href="{{ route('operations.purchases', ['brand_id' => $brand->id]) }}">View lines</a>
                            @endif
                        </td>
                        <td class="ui-col-num catalog-num">{{ $brand->purchase_items_count ? number_format((float) ($purchaseValues[$brand->id] ?? 0), 2) : '—' }}</td>
                        <td class="catalog-date">{{ $brand->created_at?->format('M j, Y') }}</td>
                        @if ($isAdmin)
                            <td class="catalog-col-actions">
                                <div class="catalog-actions">
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                        type="button"
                                        data-dialog-open="edit-brand-{{ $brand->id }}"
                                        aria-label="Edit"
                                    >
                                        <x-icon name="edit" />
                                    </button>
                                    <form method="POST" action="{{ route('operations.brands.toggle', $brand) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button
                                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn {{ $brand->is_active ? 'is-danger' : 'is-success' }}"
                                            type="submit"
                                            aria-label="{{ $brand->is_active ? 'Deactivate' : 'Activate' }}"
                                        >
                                            <x-icon :name="$brand->is_active ? 'close' : 'check-circle'" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-table.empty :colspan="$isAdmin ? 8 : 7" title="No brands found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $brands->links() }}</x-slot:footer>
        </x-table>

        <x-dialog-form id="add-brand" class="asset-action-form" title="Add brand" :action="route('operations.brands.store')" submit="Save brand" size="sm">
            <x-form.field scope="add-brand" name="name" label="Brand name" :value="request('name')" placeholder="e.g. Dell" required maxlength="255" :wide="true" />
            <x-form.field scope="add-brand" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
            <x-form.field scope="add-brand" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" value="1" :wide="true" />
        </x-dialog-form>

        @if ($isAdmin)
            @foreach ($brands as $brand)
                <x-dialog-form :id="'edit-brand-'.$brand->id" class="asset-action-form" title="Edit brand" :action="route('operations.brands.update', $brand)" method="PUT" size="sm">
                    <x-form.field :scope="'edit-brand-'.$brand->id" name="name" label="Brand name" :value="$brand->name" required maxlength="255" :wide="true" />
                    <x-form.field :scope="'edit-brand-'.$brand->id" name="description" label="Description" type="textarea" :value="$brand->description" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
                    <x-form.field :scope="'edit-brand-'.$brand->id" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" :value="$brand->is_active ? 1 : 0" :wide="true" />
                </x-dialog-form>
            @endforeach
        @endif
    </div>

    <style>
        .catalog-page .ui-page-header { margin-bottom: 18px; }
        .catalog-table { border-radius: 14px; }
        .catalog-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.05em;
        }
        .brands-table .ui-table {
            table-layout: fixed;
            width: 100%;
        }
        .brands-table .ui-table th:nth-child(1) { width: 17%; }
        .brands-table .ui-table th:nth-child(2) { width: 11%; }
        .brands-table .ui-table th:nth-child(3) { width: 8%; }
        .brands-table .ui-table th:nth-child(4) { width: 16%; }
        .brands-table .ui-table th:nth-child(5) { width: 13%; }
        .brands-table .ui-table th:nth-child(6) { width: 14%; }
        .brands-table .ui-table th:nth-child(7) { width: 11%; }
        .brands-table .ui-table th:nth-child(8) { width: 10%; }
        .brands-table .ui-table th,
        .brands-table .ui-table td { padding: 11px 10px; }
        .catalog-num { font-variant-numeric: tabular-nums; }
        .catalog-date { font-variant-numeric: tabular-nums; color: var(--color-muted); }
        .catalog-col-actions { text-align: left !important; }
        .catalog-actions {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 6px;
        }
        .catalog-actions form { display: inline-flex; margin: 0; }
        .catalog-count-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 26px;
            padding: 2px 8px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .catalog-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
        .catalog-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
    </style>
</x-layouts.app>
