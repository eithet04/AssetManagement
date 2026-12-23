@php
    $isAdmin = auth()->user()->role?->slug === \App\Models\User::ROLE_ADMIN;
    $hasFilters = filled($selectedSupplierId) || ($status && $status !== 'all');
@endphp

<x-layouts.app title="Suppliers">
    <div class="ui-page catalog-page">
        <x-page-header title="Suppliers">
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-supplier"><x-icon name="plus" /> Add supplier</button>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card catalog-filter-card" aria-label="Filter suppliers">
            <x-filter-bar :action="route('operations.suppliers')" :active="$hasFilters">
                <x-form.field name="supplier_id" id="supplier-search" label="Supplier" type="select" :options="$supplierOptions" :value="$selectedSupplierId" placeholder="All suppliers" data-searchable data-display-selected data-search-label="Search suppliers" />
                <div class="ui-field">
                    <label class="ui-label" for="supplier-status">Status</label>
                    <select class="ui-control" id="supplier-status" name="status">
                        <option value="all">All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                    </select>
                </div>
            </x-filter-bar>
        </section>

        <x-table caption="Supplier master" class="catalog-table">
            <thead>
                <tr>
                    <th>Supplier</th>
                    <th>Status</th>
                    <th class="ui-col-num">Purchases</th>
                    <th>Created</th>
                    @if ($isAdmin)
                        <th class="catalog-col-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($suppliers as $supplier)
                    <tr>
                        <td>
                            <span class="ui-cell-main">{{ $supplier->name }}</span>
                            @if ($supplier->description)
                                <span class="ui-cell-sub">{{ $supplier->description }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$supplier->is_active ? 'success' : 'neutral'">{{ $supplier->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="ui-col-num">
                            @if ($supplier->purchase_masters_count > 0)
                                <a class="catalog-count-pill is-primary" href="{{ route('operations.purchases', ['supplier_id' => $supplier->id]) }}" title="View purchases">{{ number_format($supplier->purchase_masters_count) }}</a>
                            @else
                                <span class="catalog-zero">0</span>
                            @endif
                        </td>
                        <td class="catalog-date">{{ $supplier->created_at?->format('M j, Y') }}</td>
                        @if ($isAdmin)
                            <td class="catalog-col-actions">
                                <div class="catalog-actions">
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                        type="button"
                                        data-dialog-open="edit-supplier-{{ $supplier->id }}"
                                        aria-label="Edit"
                                    >
                                        <x-icon name="edit" />
                                    </button>
                                    <form method="POST" action="{{ route('operations.suppliers.toggle', $supplier) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button
                                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn {{ $supplier->is_active ? 'is-danger' : 'is-success' }}"
                                            type="submit"
                                            aria-label="{{ $supplier->is_active ? 'Deactivate' : 'Activate' }}"
                                        >
                                            <x-icon :name="$supplier->is_active ? 'close' : 'check-circle'" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-table.empty :colspan="$isAdmin ? 5 : 4" title="No suppliers found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $suppliers->links() }}</x-slot:footer>
        </x-table>

        <x-dialog-form id="add-supplier" class="asset-action-form" title="Add supplier" :action="route('operations.suppliers.store')" submit="Save supplier" size="sm">
            <x-form.field scope="add-supplier" name="name" label="Supplier name" :value="request('name')" placeholder="e.g. Tech Supplies Co." required maxlength="255" :wide="true" />
            <x-form.field scope="add-supplier" name="description" label="Description" type="textarea" rows="2" placeholder="Optional notes or contact info" maxlength="2000" :wide="true" />
            <x-form.field scope="add-supplier" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" value="1" :wide="true" />
        </x-dialog-form>

        @if ($isAdmin)
            @foreach ($suppliers as $supplier)
                <x-dialog-form :id="'edit-supplier-'.$supplier->id" class="asset-action-form" title="Edit supplier" :action="route('operations.suppliers.update', $supplier)" method="PUT" size="sm">
                    <x-form.field :scope="'edit-supplier-'.$supplier->id" name="name" label="Supplier name" :value="$supplier->name" required maxlength="255" :wide="true" />
                    <x-form.field :scope="'edit-supplier-'.$supplier->id" name="description" label="Description" type="textarea" :value="$supplier->description" rows="2" placeholder="Optional notes or contact info" maxlength="2000" :wide="true" />
                    <x-form.field :scope="'edit-supplier-'.$supplier->id" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" :value="$supplier->is_active ? 1 : 0" :wide="true" />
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
            letter-spacing: 0.055em;
        }
        .catalog-table .ui-table th,
        .catalog-table .ui-table td { padding: 12px 14px; }
        .catalog-date { white-space: nowrap; font-variant-numeric: tabular-nums; color: var(--color-muted); }
        .catalog-col-actions { text-align: left !important; width: 100px; }
        .catalog-actions {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 4px;
        }
        .catalog-actions form { display: inline-flex; margin: 0; }
        .catalog-actions .is-deactivate:hover { color: var(--color-danger); background: var(--color-danger-soft); }
        .catalog-actions .is-activate:hover { color: #047857; background: #ecfdf5; }
        .catalog-count-pill {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-width: 28px;
            padding: 2px 9px;
            border-radius: 999px;
            font-size: 0.78rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
            text-decoration: none;
        }
        .catalog-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
        .catalog-count-pill.is-primary:hover { filter: brightness(0.95); }
        .catalog-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
    </style>
</x-layouts.app>
