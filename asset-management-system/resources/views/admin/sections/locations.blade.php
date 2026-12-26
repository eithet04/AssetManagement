<div class="admin-narrow-shell">
    <x-page-header :title="$pageTitle">
        <x-slot:actions>
            <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-location"><x-icon name="plus" /> Add location</button>
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <x-table caption="Locations" class="admin-list-table admin-locations-table">
        <thead>
            <tr>
                <th>Location</th>
                <th class="admin-col-count">Assets</th>
                <th>Status</th>
                <th class="admin-col-actions">Actions</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($locations as $location)
                <tr>
                    <td>
                        <div class="ui-asset-cell">
                            <span class="ui-asset-icon"><x-icon name="locations" /></span>
                            <span class="ui-cell-main">{{ $location->name }}</span>
                        </div>
                    </td>
                    <td class="admin-col-count">
                        @if ($location->assets_count > 0)
                            <span class="admin-count-pill is-primary">{{ number_format($location->assets_count) }}</span>
                        @else
                            <span class="admin-zero">0</span>
                        @endif
                    </td>
                    <td><x-badge :status="$location->is_active ? 'active' : 'inactive'">{{ $location->is_active ? 'Active' : 'Archived' }}</x-badge></td>
                    <td class="admin-col-actions">
                        <div class="admin-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                data-dialog-open="edit-location-{{ $location->id }}"
                                aria-label="Edit"
                            >
                                <x-icon name="edit" />
                            </button>
                            @php($locationInUse = ($location->assets_count + $location->employees_count + $location->asset_assignments_count + $location->stored_consumables_count + $location->children_count) > 0)
                            <x-delete-button
                                :action="route('admin.locations.destroy', $location)"
                                confirm="Delete this location from active use?"
                                icon="ban"
                                class="ui-icon-btn is-danger"
                                aria-label="Delete"
                                :disabled="$locationInUse"
                                :tooltip="$locationInUse ? 'In use — cannot be deleted' : null"
                            />
                        </div>
                    </td>
                </tr>
            @empty
                <x-table.empty colspan="4" title="No locations yet." icon="locations">
                    <button class="ui-btn ui-btn-primary ui-btn-sm" type="button" data-dialog-open="add-location"><x-icon name="plus" /> Add location</button>
                </x-table.empty>
            @endforelse
        </tbody>
    </x-table>
</div>

<x-dialog-form id="add-location" class="asset-action-form" title="Add location" :action="route('admin.locations.store')" submit="Add location" size="sm">
    <x-form.field scope="add-location" name="name" label="Location name" required maxlength="255" placeholder="e.g. Main Office, Storage Room A, Branch 2" :wide="true" />
</x-dialog-form>

@foreach ($locations as $location)
    @php($scope = 'edit-location-'.$location->id)
    <x-dialog-form :id="$scope" class="asset-action-form" title="Edit location" :action="route('admin.locations.update', $location)" method="PUT" size="sm">
        <x-form.field :scope="$scope" name="name" label="Location name" :value="$location->name" required maxlength="255" :wide="true" />
        <x-form.field :scope="$scope" name="is_active" label="Status" type="select" :options="['1' => 'Active', '0' => 'Archived']" :value="$location->is_active ? '1' : '0'" :wide="true" required />
    </x-dialog-form>
@endforeach

<style>
    .admin-list-table { border-radius: 14px; }
    .admin-list-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .admin-locations-table .ui-table { table-layout: fixed; width: 100%; }
    .admin-locations-table .ui-table th:nth-child(1) { width: 46%; }
    .admin-locations-table .ui-table th:nth-child(2) { width: 16%; }
    .admin-locations-table .ui-table th:nth-child(3) { width: 22%; }
    .admin-locations-table .ui-table th:nth-child(4) { width: 16%; }
    .admin-col-actions { text-align: left !important; }
    @media (max-width: 640px) {
        .admin-locations-table .ui-table { table-layout: auto; }
    }
    .admin-actions {
        display: flex;
        align-items: center;
        justify-content: flex-start;
        gap: 6px;
    }
    .admin-actions form { display: inline-flex; margin: 0; }
    .admin-count-pill {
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
    .admin-count-pill.is-primary { background: var(--color-primary-soft); color: var(--color-primary-ink); }
    .admin-zero { color: var(--color-subtle); font-variant-numeric: tabular-nums; }
</style>