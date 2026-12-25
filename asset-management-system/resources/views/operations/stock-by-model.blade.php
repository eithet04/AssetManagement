@php
    $hasFilters = collect($filters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty();
    $modelCount = $stockSummary->count();
@endphp

<x-layouts.app title="Stock by model" section="Assets">
    <div class="ui-page stock-model-page">
        <x-page-header title="Stock by model">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.assets') }}"><x-icon name="assets" /> Asset register</a>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.index') }}"><x-icon name="categories" /> Consumables</a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card stock-filter-card" aria-label="Filter stock by model">
            <x-filter-bar :action="route('operations.stock-by-model')" :active="$hasFilters">
                <label class="ui-field">
                    <span class="ui-label">Search</span>
                    <input class="ui-control" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Model, brand or item">
                </label>
                <label class="ui-field">
                    <span class="ui-label">Item</span>
                    <select class="ui-control" name="category_id">
                        <option value="">All items</option>
                        @foreach ($categories as $category)
                            <option value="{{ $category->id }}" @selected(($filters['category_id'] ?? '') == $category->id)>{{ $category->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Status</span>
                    <select class="ui-control" name="status">
                        <option value="">All statuses</option>
                        @foreach (['available' => 'Available', 'assigned' => 'Assigned', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance', 'disposed' => 'Disposed'] as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['status'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Condition</span>
                    <select class="ui-control" name="condition">
                        <option value="">All conditions</option>
                        @foreach (['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged', 'under_maintenance' => 'Under maintenance'] as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['condition'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </x-filter-bar>
        </section>

        @if ($stockSummary->isNotEmpty() || $consumableStock->isEmpty())
            <div class="stock-section-head" id="stock">
                <h2>Asset models</h2>
                <span class="stock-count-pill">{{ number_format($modelCount) }}</span>
            </div>

            <x-table caption="Stock by model" class="stock-model-table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Model</th>
                        <th class="ui-col-num">Total</th>
                        <th class="ui-col-num">Available</th>
                        <th class="ui-col-num">Assigned</th>
                        <th class="ui-col-num">Maintenance</th>
                        <th class="ui-col-num">Damaged</th>
                        <th class="ui-col-num">Disposed</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($stockSummary as $row)
                        <tr>
                            <td><span class="stock-cat-pill">{{ $row['category'] }}</span></td>
                            <td><span class="ui-cell-main">{{ $row['label'] ?: 'Unnamed' }}</span></td>
                            <td class="ui-col-num"><strong class="stock-total-num">{{ number_format($row['in_use_total']) }}</strong></td>
                            <td class="ui-col-num">
                                @if ($row['available'] > 0)
                                    <span class="stock-num-pill is-success">{{ number_format($row['available']) }}</span>
                                @else
                                    <span class="stock-zero">0</span>
                                @endif
                            </td>
                            <td class="ui-col-num">
                                @if ($row['assigned'] > 0)
                                    <span class="stock-num-pill is-info">{{ number_format($row['assigned']) }}</span>
                                @else
                                    <span class="stock-zero">0</span>
                                @endif
                            </td>
                            <td class="ui-col-num">
                                @if ($row['under_maintenance'] > 0)
                                    <span class="stock-num-pill is-warning">{{ number_format($row['under_maintenance']) }}</span>
                                @else
                                    <span class="stock-zero">0</span>
                                @endif
                            </td>
                            <td class="ui-col-num">
                                @if ($row['damaged'] > 0)
                                    <span class="stock-num-pill is-danger">{{ number_format($row['damaged']) }}</span>
                                @else
                                    <span class="stock-zero">0</span>
                                @endif
                            </td>
                            <td class="ui-col-num">
                                @if ($row['disposed'] > 0)
                                    <span class="stock-num-pill is-neutral">{{ number_format($row['disposed']) }}</span>
                                @else
                                    <span class="stock-zero">0</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <x-table.empty colspan="8" title="No models match these filters." />
                    @endforelse
                </tbody>
            </x-table>
        @endif

        @if ($consumableStock->isNotEmpty())
            <div class="stock-section-head">
                <h2>Consumable stock</h2>
                <span class="stock-count-pill">{{ number_format($consumableStock->count()) }}</span>
            </div>

            <x-table caption="Consumable stock" class="stock-model-table">
                <thead>
                    <tr>
                        <th>Item</th>
                        <th>Brand</th>
                        <th class="ui-col-num">On hand</th>
                        <th>Unit</th>
                        <th class="ui-col-num">Minimum</th>
                        <th>Stock status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($consumableStock as $item)
                        @php($statusKey = $item->stockStatus())
                        <tr>
                            <td><a class="ui-cell-main ui-link" href="{{ route('operations.consumables.show', $item) }}">{{ $item->name }}</a></td>
                            <td>{{ $item->brand?->name ?? '—' }}</td>
                            <td class="ui-col-num"><strong class="stock-total-num">{{ number_format($item->current_stock) }}</strong></td>
                            <td>{{ $item->unit_of_measure }}</td>
                            <td class="ui-col-num">{{ number_format($item->minimum_stock) }}</td>
                            <td>
                                <span class="stock-status-pill is-{{ $statusKey }}">
                                    {{ ['healthy' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'][$statusKey] }}
                                </span>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
    </div>

    <style>
        .stock-model-page .ui-page-header { margin-bottom: 18px; }

        .stock-section-head {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 20px 0 12px;
        }
        .stock-section-head h2 {
            margin: 0;
            font-size: 1.08rem;
            letter-spacing: -0.02em;
            color: var(--color-ink);
        }
        .stock-count-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.75rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .stock-model-table { border-radius: 14px; }
        .stock-model-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .stock-model-table .ui-table th,
        .stock-model-table .ui-table td { padding: 11px 14px; }
        .stock-cat-pill {
            display: inline-flex;
            align-items: center;
            padding: 3px 9px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-ink);
            font-size: 0.76rem;
            font-weight: 600;
            white-space: nowrap;
        }
        .stock-total-num {
            font-variant-numeric: tabular-nums;
            color: var(--color-ink);
        }
        .stock-zero {
            color: var(--color-subtle);
            font-variant-numeric: tabular-nums;
        }
        .stock-num-pill {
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
        .stock-num-pill.is-success,
        .stock-status-pill.is-healthy { background: var(--color-primary-soft); color: var(--color-primary-ink); border: 1px solid color-mix(in srgb, var(--color-primary) 22%, var(--color-border)); }
        .stock-num-pill.is-info { background: var(--color-surface-muted); color: var(--color-ink); border: 1px solid var(--color-border); }
        .stock-num-pill.is-warning,
        .stock-status-pill.is-low { background: var(--color-surface-muted); color: var(--color-ink); border: 1px solid var(--color-border-strong); }
        .stock-num-pill.is-danger,
        .stock-status-pill.is-out { background: var(--color-danger-soft); color: var(--color-danger); border: 1px solid color-mix(in srgb, var(--color-danger) 28%, var(--color-border)); }
        .stock-num-pill.is-neutral { background: var(--color-surface-muted); color: var(--color-muted); border: 1px solid var(--color-border); }
        .stock-status-pill {
            display: inline-flex;
            align-items: center;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 650;
            white-space: nowrap;
        }
        @media (max-width: 760px) {
            .stock-model-table .ui-table { min-width: 680px; }
        }
    </style>
</x-layouts.app>
