@php
    $isAdmin = auth()->user()->role?->slug === \App\Models\User::ROLE_ADMIN;
    $hasFilters = filled($search) || ($status && $status !== 'all');
@endphp

<x-layouts.app title="Disposal reasons">
    <div class="ui-page catalog-page">
        <x-page-header title="Disposal reasons">
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-disposal-reason"><x-icon name="plus" /> Add reason</button>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card catalog-filter-card" aria-label="Filter disposal reasons">
            <x-filter-bar :action="route('operations.disposal-reasons')" :active="$hasFilters">
                <x-form.field name="q" id="disposal-reason-search" label="Search" type="search" :value="$search" placeholder="Search disposal reasons" />
                <div class="ui-field">
                    <label class="ui-label" for="disposal-reason-status">Status</label>
                    <select class="ui-control" id="disposal-reason-status" name="status">
                        <option value="all">All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                    </select>
                </div>
            </x-filter-bar>
        </section>

        <x-table caption="Disposal reasons master" class="catalog-table">
            <thead>
                <tr>
                    <th>Reason</th>
                    <th>Status</th>
                    <th class="ui-col-num">Disposals</th>
                    <th>Created</th>
                    @if ($isAdmin)
                        <th class="catalog-col-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($reasons as $reason)
                    <tr>
                        <td>
                            <span class="ui-cell-main">{{ $reason->name }}</span>
                            @if ($reason->description)
                                <span class="ui-cell-sub">{{ $reason->description }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$reason->is_active ? 'success' : 'neutral'">{{ $reason->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="ui-col-num">
                            @if ($reason->disposals_count > 0)
                                <span class="catalog-count-pill is-primary">{{ number_format($reason->disposals_count) }}</span>
                            @else
                                <span class="catalog-zero">0</span>
                            @endif
                        </td>
                        <td class="catalog-date">{{ $reason->created_at?->format('M j, Y') }}</td>
                        @if ($isAdmin)
                            <td class="catalog-col-actions">
                                <div class="catalog-actions">
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                        type="button"
                                        data-dialog-open="edit-disposal-reason-{{ $reason->id }}"
                                        aria-label="Edit"
                                    >
                                        <x-icon name="edit" />
                                    </button>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-table.empty :colspan="$isAdmin ? 5 : 4" title="No disposal reasons found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $reasons->links() }}</x-slot:footer>
        </x-table>

        <x-dialog-form id="add-disposal-reason" class="asset-action-form" title="Add disposal reason" :action="route('operations.disposal-reasons.store')" submit="Save reason" size="sm">
            <x-form.field scope="add-disposal-reason" name="name" label="Reason name" placeholder="e.g. Warranty Replacement" required maxlength="255" :wide="true" />
            <x-form.field scope="add-disposal-reason" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" :wide="true" />
            <x-form.field scope="add-disposal-reason" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" value="1" :wide="true" />
        </x-dialog-form>

        @if ($isAdmin)
            @foreach ($reasons as $reason)
                <x-dialog-form :id="'edit-disposal-reason-'.$reason->id" class="asset-action-form" title="Edit disposal reason" :action="route('operations.disposal-reasons.update', $reason)" method="PUT" size="sm">
                    <x-form.field :scope="'edit-disposal-reason-'.$reason->id" name="name" label="Reason name" :value="$reason->name" required maxlength="255" :wide="true" />
                    <x-form.field :scope="'edit-disposal-reason-'.$reason->id" name="description" label="Description" type="textarea" :value="$reason->description" rows="2" placeholder="Optional description" :wide="true" />
                    <x-form.field :scope="'edit-disposal-reason-'.$reason->id" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" :value="$reason->is_active ? 1 : 0" :wide="true" />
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
        .catalog-date { font-variant-numeric: tabular-nums; color: var(--color-muted); }
        .catalog-col-actions { text-align: left !important; width: 104px; }
        .catalog-actions { display: flex; align-items: center; justify-content: flex-start; gap: 6px; }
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
