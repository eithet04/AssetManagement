@php
    $isAdmin = auth()->user()->role?->slug === \App\Models\User::ROLE_ADMIN;
    $hasFilters = filled($search) || ($status && $status !== 'all');
@endphp

<x-layouts.app title="Disposal methods">
    <div class="ui-page catalog-page">
        <x-page-header title="Disposal methods">
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-disposal-method"><x-icon name="plus" /> Add method</button>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card catalog-filter-card" aria-label="Filter disposal methods">
            <x-filter-bar :action="route('operations.disposal-methods')" :active="$hasFilters">
                <x-form.field name="q" id="disposal-method-search" label="Search" type="search" :value="$search" placeholder="Search disposal methods" />
                <div class="ui-field">
                    <label class="ui-label" for="disposal-method-status">Status</label>
                    <select class="ui-control" id="disposal-method-status" name="status">
                        <option value="all">All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                    </select>
                </div>
            </x-filter-bar>
        </section>

        <x-table caption="Disposal methods master" class="catalog-table">
            <thead>
                <tr>
                    <th>Method</th>
                    <th>Status</th>
                    <th class="ui-col-num">Disposals</th>
                    <th>Created</th>
                    @if ($isAdmin)
                        <th class="catalog-col-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($methods as $method)
                    <tr>
                        <td>
                            <span class="ui-cell-main">{{ $method->name }}</span>
                            @if ($method->description)
                                <span class="ui-cell-sub">{{ $method->description }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$method->is_active ? 'success' : 'neutral'">{{ $method->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="ui-col-num">
                            @if ($method->disposals_count > 0)
                                <span class="catalog-count-pill is-primary">{{ number_format($method->disposals_count) }}</span>
                            @else
                                <span class="catalog-zero">0</span>
                            @endif
                        </td>
                        <td class="catalog-date">{{ $method->created_at?->format('M j, Y') }}</td>
                        @if ($isAdmin)
                            <td class="catalog-col-actions">
                                <div class="catalog-actions">
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                        type="button"
                                        data-dialog-open="edit-disposal-method-{{ $method->id }}"
                                        aria-label="Edit"
                                    >
                                        <x-icon name="edit" />
                                    </button>
                                    <form method="POST" action="{{ route('operations.disposal-methods.toggle', $method) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button
                                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn {{ $method->is_active ? 'is-danger' : 'is-success' }}"
                                            type="submit"
                                            aria-label="{{ $method->is_active ? 'Deactivate' : 'Activate' }}"
                                        >
                                            <x-icon :name="$method->is_active ? 'close' : 'check-circle'" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-table.empty :colspan="$isAdmin ? 5 : 4" title="No disposal methods found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $methods->links() }}</x-slot:footer>
        </x-table>

        <x-dialog-form id="add-disposal-method" class="asset-action-form" title="Add disposal method" :action="route('operations.disposal-methods.store')" submit="Save method" size="sm">
            <x-form.field scope="add-disposal-method" name="name" label="Method name" placeholder="e.g. Auction" required maxlength="255" :wide="true" />
            <x-form.field scope="add-disposal-method" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
            <x-form.field scope="add-disposal-method" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" value="1" :wide="true" />
        </x-dialog-form>

        @if ($isAdmin)
            @foreach ($methods as $method)
                <x-dialog-form :id="'edit-disposal-method-'.$method->id" class="asset-action-form" title="Edit disposal method" :action="route('operations.disposal-methods.update', $method)" method="PUT" size="sm">
                    <x-form.field :scope="'edit-disposal-method-'.$method->id" name="name" label="Method name" :value="$method->name" required maxlength="255" :wide="true" />
                    <x-form.field :scope="'edit-disposal-method-'.$method->id" name="description" label="Description" type="textarea" :value="$method->description" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
                    <x-form.field :scope="'edit-disposal-method-'.$method->id" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" :value="$method->is_active ? 1 : 0" :wide="true" />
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
