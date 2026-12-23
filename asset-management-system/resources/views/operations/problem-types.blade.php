@php
    $isAdmin = auth()->user()->role?->slug === \App\Models\User::ROLE_ADMIN;
    $hasFilters = filled($search) || ($status && $status !== 'all');
@endphp

<x-layouts.app title="Problem types">
    <div class="ui-page catalog-page">
        <x-page-header title="Problem types">
            <x-slot:actions>
                <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="add-problem-type"><x-icon name="plus" /> Add problem type</button>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card catalog-filter-card" aria-label="Filter problem types">
            <x-filter-bar :action="route('operations.problem-types')" :active="$hasFilters">
                <x-form.field name="q" id="problem-type-search" label="Search" type="search" :value="$search" placeholder="Search problem types" />
                <div class="ui-field">
                    <label class="ui-label" for="problem-type-status">Status</label>
                    <select class="ui-control" id="problem-type-status" name="status">
                        <option value="all">All statuses</option>
                        <option value="active" @selected($status === 'active')>Active</option>
                        <option value="inactive" @selected($status === 'inactive')>Inactive</option>
                    </select>
                </div>
            </x-filter-bar>
        </section>

        <x-table caption="Maintenance problem types" class="catalog-table">
            <thead>
                <tr>
                    <th>Problem type</th>
                    <th>Status</th>
                    <th class="ui-col-num">Reports</th>
                    <th>Created</th>
                    @if ($isAdmin)
                        <th class="catalog-col-actions">Actions</th>
                    @endif
                </tr>
            </thead>
            <tbody>
                @forelse ($problemTypes as $problemType)
                    <tr>
                        <td>
                            <span class="ui-cell-main">{{ $problemType->name }}</span>
                            @if ($problemType->description)
                                <span class="ui-cell-sub">{{ $problemType->description }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$problemType->is_active ? 'success' : 'neutral'">{{ $problemType->is_active ? 'Active' : 'Inactive' }}</x-badge></td>
                        <td class="ui-col-num">
                            @if ($problemType->maintenance_records_count > 0)
                                <span class="catalog-count-pill is-primary">{{ number_format($problemType->maintenance_records_count) }}</span>
                            @else
                                <span class="catalog-zero">0</span>
                            @endif
                        </td>
                        <td class="catalog-date">{{ $problemType->created_at?->format('M j, Y') }}</td>
                        @if ($isAdmin)
                            <td class="catalog-col-actions">
                                <div class="catalog-actions">
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                        type="button"
                                        data-dialog-open="edit-problem-type-{{ $problemType->id }}"
                                        aria-label="Edit {{ $problemType->name }}"
                                    >
                                        <x-icon name="edit" />
                                    </button>
                                    <form method="POST" action="{{ route('operations.problem-types.toggle', $problemType) }}">
                                        @csrf
                                        @method('PATCH')
                                        <button
                                            class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn {{ $problemType->is_active ? 'is-danger' : 'is-success' }}"
                                            type="submit"
                                            aria-label="{{ $problemType->is_active ? 'Deactivate' : 'Activate' }}"
                                        >
                                            <x-icon :name="$problemType->is_active ? 'close' : 'check-circle'" />
                                        </button>
                                    </form>
                                </div>
                            </td>
                        @endif
                    </tr>
                @empty
                    <x-table.empty :colspan="$isAdmin ? 5 : 4" title="No problem types found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $problemTypes->links() }}</x-slot:footer>
        </x-table>

        <x-dialog-form id="add-problem-type" class="asset-action-form" title="Add problem type" :action="route('operations.problem-types.store')" submit="Save problem type" size="sm">
            <x-form.field scope="add-problem-type" name="name" label="Problem type name" placeholder="e.g. Calibration, Electrical, Engine Fault" required maxlength="255" :wide="true" />
            <x-form.field scope="add-problem-type" name="description" label="Description" type="textarea" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
            <x-form.field scope="add-problem-type" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" value="1" :wide="true" />
        </x-dialog-form>

        @if ($isAdmin)
            @foreach ($problemTypes as $problemType)
                <x-dialog-form :id="'edit-problem-type-'.$problemType->id" class="asset-action-form" title="Edit problem type" :action="route('operations.problem-types.update', $problemType)" method="PUT" size="sm">
                    <x-form.field :scope="'edit-problem-type-'.$problemType->id" name="name" label="Problem type name" :value="$problemType->name" required maxlength="255" :wide="true" />
                    <x-form.field :scope="'edit-problem-type-'.$problemType->id" name="description" label="Description" type="textarea" :value="$problemType->description" rows="2" placeholder="Optional description" maxlength="2000" :wide="true" />
                    <x-form.field :scope="'edit-problem-type-'.$problemType->id" name="is_active" label="Status" type="select" :options="[1 => 'Active', 0 => 'Inactive']" :value="$problemType->is_active ? 1 : 0" :wide="true" />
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
            min-width: 28px;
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
