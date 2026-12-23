<x-page-header :title="$pageTitle">
    @if ($role === 'admin')
        <x-slot:actions>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-category"><x-icon name="plus" /> Add item</button>
        </x-slot:actions>
    @endif
</x-page-header>

<x-flash-messages />

@if ($role === 'admin')
    <x-table caption="Items" class="catalog-table">
        <thead>
            <tr>
                <th>Item</th>
                <th class="ui-col-num">Registered assets</th>
                <th class="ui-col-num">Consumable units</th>
                <th>Maintenance</th>
                <th>Status</th>
                <th class="catalog-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($categories as $category)
                <tr>
                    <td>
                        <div class="ui-asset-cell">
                            <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($category)" /></span>
                            <span class="ui-cell-main">{{ $category->name }}</span>
                        </div>
                    </td>
                    <td class="ui-col-num">
                        @if ($category->assets_count > 0)
                            <span class="catalog-count-pill is-primary">{{ number_format($category->assets_count) }}</span>
                        @else
                            <span class="catalog-zero">0</span>
                        @endif
                    </td>
                    <td class="ui-col-num">
                        @if ($category->consumable_stock !== null && (int) $category->consumable_stock > 0)
                            <span class="catalog-count-pill is-success">{{ number_format((int) $category->consumable_stock) }}</span>
                        @elseif ($category->consumable_stock !== null)
                            <span class="catalog-zero">0</span>
                        @else
                            <span class="catalog-zero">—</span>
                        @endif
                    </td>
                    <td>
                        <x-badge :tone="$category->requires_maintenance ? 'info' : 'neutral'">
                            {{ $category->requires_maintenance ? 'Eligible' : 'Not required' }}
                        </x-badge>
                    </td>
                    <td><x-badge :status="$category->is_active ? 'active' : 'inactive'">{{ $category->is_active ? 'Active' : 'Archived' }}</x-badge></td>
                    <td class="catalog-col-actions">
                        <div class="catalog-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                data-dialog-open="edit-category-{{ $category->id }}"
                                aria-label="Edit"
                            >
                                <x-icon name="edit" />
                            </button>
                            <x-delete-button
                                :action="route('admin.categories.destroy', $category)"
                                confirm="Delete this item from active use? Existing asset records will be retained."
                                icon="disposals"
                                class="ui-icon-btn is-danger"
                                aria-label="Delete"
                            />
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="6" title="No items yet.">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="add-category"><x-icon name="plus" /> Add item</button>
                </x-table.empty>
            @endforelse
        </tbody>
        <x-slot:footer>{{ $categories->links() }}</x-slot:footer>
    </x-table>

    <x-dialog-form id="add-category" class="asset-action-form" title="Add item" :action="route('admin.categories.store')" submit="Add item" size="sm">
        <x-form.field scope="add-category" name="name" label="Item name" required maxlength="255" placeholder="e.g. Tablet, Medical Monitor, Generator" :wide="true" />
        <x-form.field scope="add-category" name="requires_maintenance" label="Maintenance eligible" type="select" :options="['1' => 'Yes — eligible for maintenance & inspection', '0' => 'No — maintenance not required']" value="1" :wide="true" required />
    </x-dialog-form>

    @foreach ($categories as $category)
        @php($scope = 'edit-category-'.$category->id)
        <x-dialog-form :id="$scope" class="asset-action-form" title="Edit item" :action="route('admin.categories.update', $category)" method="PUT" size="sm">
            <x-form.field :scope="$scope" name="name" label="Item name" :value="$category->name" required maxlength="255" :wide="true" />
            <x-form.field :scope="$scope" name="requires_maintenance" label="Maintenance eligible" type="select" :options="['1' => 'Yes — eligible for maintenance & inspection', '0' => 'No — maintenance not required']" :value="$category->requires_maintenance ? '1' : '0'" :wide="true" required />
            <x-form.field :scope="$scope" name="is_active" label="Status" type="select" :options="['1' => 'Active', '0' => 'Archived']" :value="$category->is_active ? '1' : '0'" :wide="true" />
        </x-dialog-form>
    @endforeach
@else
    <x-table caption="Items" class="catalog-table">
        <thead>
            <tr>
                <th>Item</th>
                <th>Code</th>
                <th>Parent item</th>
                <th class="ui-col-num">Registered assets</th>
                <th class="ui-col-num">Consumable units</th>
                <th>Status</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($categories as $category)
                <tr>
                    <td>
                        <div class="ui-asset-cell">
                            <span class="ui-asset-icon"><x-icon :name="\App\Support\AssetIcon::for($category)" /></span>
                            <span class="ui-cell-main">{{ $category->name }}</span>
                        </div>
                    </td>
                    <td><span class="ui-code">{{ $category->code ?? '—' }}</span></td>
                    <td>{{ $category->parent?->name ?? '—' }}</td>
                    <td class="ui-col-num">{{ number_format($category->assets_count) }}</td>
                    <td class="ui-col-num">{{ $category->consumable_stock === null ? '—' : number_format((int) $category->consumable_stock) }}</td>
                    <td><x-badge :status="$category->is_active ? 'active' : 'inactive'" /></td>
                </tr>
            @empty
                <x-table.empty colspan="6" title="No items are configured." />
            @endforelse
        </tbody>
        <x-slot:footer>{{ $categories->links() }}</x-slot:footer>
    </x-table>
@endif

<style>
    .catalog-table { border-radius: 14px; }
    .catalog-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .catalog-table .ui-table th,
    .catalog-table .ui-table td { padding: 12px 14px; }
    .catalog-col-actions { text-align: left !important; width: 108px; }
    .catalog-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 4px;
    }
    .catalog-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 28px;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 0.78rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .catalog-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
    .catalog-count-pill.is-success { background: #e2f4eb; color: #14633e; }
    .catalog-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
</style>
