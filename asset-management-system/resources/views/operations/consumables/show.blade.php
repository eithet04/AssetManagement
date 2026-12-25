<x-layouts.app :title="$item->name.' · Consumable inventory'">
    @php
        $stockStatus = $item->stockStatus();
        $stockLabel = ['healthy' => 'In stock', 'low' => 'Low stock', 'out' => 'Out of stock'][$stockStatus];
        $canToggleStatus = in_array(auth()->user()->role?->slug, [\App\Models\User::ROLE_ADMIN, \App\Models\User::ROLE_ASSET_CONTROLLER], true);
    @endphp

    <div class="ui-page consumable-show-page">
        <x-page-header :title="$item->name">
            <x-slot:actions>
                @if($canToggleStatus)
                    @php
                        $consumableInUse = $item->is_active && ($item->current_stock > 0 || $transactions->total() > 0);
                    @endphp
                    <form method="POST" action="{{ route('operations.consumables.status', $item) }}">
                        @csrf
                        @method('PUT')
                        <button
                            class="ui-btn ui-btn-secondary"
                            type="submit"
                            @disabled($consumableInUse)
                            @if ($consumableInUse) title="In use — items with stock or history cannot be deactivated" @endif
                        >
                            {{ $item->is_active ? 'Deactivate item' : 'Activate item' }}
                        </button>
                    </form>
                @endif
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.index') }}">
                    <x-icon name="chevron-left" /> Back to inventory
                </a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card consumable-hero-card">
            <div class="consumable-hero-main">
                <div class="consumable-hero-badges">
                    <x-badge :status="$item->is_active ? 'active' : 'inactive'" />
                    <span class="consumable-hero-status is-{{ $stockStatus }}">{{ $stockLabel }}</span>
                    <span class="consumable-hero-id">#{{ $item->item_id }}</span>
                </div>

                @if($item->description)
                    <p class="consumable-hero-desc">{{ $item->description }}</p>
                @endif

                <div class="consumable-meta-rail">
                    <div>
                        <span>Item type</span>
                        <strong>{{ $item->category?->name ?? '—' }}</strong>
                    </div>
                    <div>
                        <span>Brand</span>
                        <strong>{{ $item->brand?->name ?? '—' }}</strong>
                    </div>
                    <div>
                        <span>Storage location</span>
                        <strong>{{ $item->storageLocation?->name ?? '—' }}</strong>
                    </div>
                    <div>
                        <span>Unit cost</span>
                        <strong>{{ $item->unit_cost === null ? '—' : $currency.' '.number_format((float)$item->unit_cost, 0) }}</strong>
                    </div>
                    <div>
                        <span>Created</span>
                        <strong>{{ $item->created_at->format('M j, Y') }}</strong>
                    </div>
                    <div>
                        <span>Updated</span>
                        <strong>{{ $item->updated_at->format('M j, Y') }}</strong>
                    </div>
                </div>
            </div>

            <div class="consumable-hero-metric">
                <span class="consumable-hero-metric-label">Current stock</span>
                <strong class="consumable-hero-metric-value">{{ number_format($item->current_stock) }} <small>{{ $item->unit_of_measure }}</small></strong>
                <span class="consumable-hero-metric-sub">Minimum {{ number_format($item->minimum_stock) }} {{ $item->unit_of_measure }}</span>
            </div>
        </section>

        <div class="consumable-history-head">
            <h2>Stock history</h2>
            <span class="consumable-history-count">{{ number_format($transactions->total()) }}</span>
        </div>

        <x-table caption="Stock transaction history" class="consumable-history-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Type</th>
                    <th>Change</th>
                    <th>Balance</th>
                    <th>Recipient / Supplier</th>
                    <th>Reference / Reason</th>
                    <th>Recorded by</th>
                </tr>
            </thead>
            <tbody>
                @forelse($transactions as $tx)
                    @php
                        $txTone = $tx->type === 'in' ? 'in' : ($tx->type === 'out' ? 'out' : 'adjustment');
                        $txLabel = ['in' => 'Stock in', 'out' => 'Given out', 'adjustment' => 'Adjustment'][$tx->type] ?? str($tx->type)->headline();
                    @endphp
                    <tr>
                        <td class="consumable-tx-date">{{ $tx->occurred_at->format('M j, Y') }}</td>
                        <td><span class="consumable-tx-type is-{{ $txTone }}">{{ $txLabel }}</span></td>
                        <td>
                            <span class="consumable-tx-change is-{{ $txTone }}">
                                {{ $tx->quantity_change > 0 ? '+' : '' }}{{ number_format($tx->quantity_change) }}
                            </span>
                        </td>
                        <td class="consumable-tx-balance">{{ number_format($tx->previous_stock) }} → <strong>{{ number_format($tx->new_stock) }}</strong></td>
                        <td>
                            {{ $tx->supplier ?? ($tx->recipientEmployee ? trim($tx->recipientEmployee->first_name.' '.$tx->recipientEmployee->last_name) : $tx->recipientLocation?->name) ?? '—' }}
                            @if($tx->recipientManager)
                                <span class="ui-cell-sub">Notified: {{ $tx->recipientManager->name }}</span>
                            @endif
                        </td>
                        <td>
                            @if($tx->purchaseRecord)
                                <a class="ui-link" href="{{ $tx->purchaseRecord->purchaseMaster ? route('operations.purchases.show', $tx->purchaseRecord->purchaseMaster) : route('operations.purchases') }}">Purchase #{{ $tx->purchaseRecord->purchase_master_id }}</a>
                            @endif
                            @if($tx->reference || $tx->reason)
                                <span class="consumable-tx-ref">{{ $tx->reference ?? str($tx->reason)->headline() }}</span>
                            @elseif(!$tx->purchaseRecord)
                                <span class="ui-muted">—</span>
                            @endif
                            @if($tx->purpose)
                                <span class="ui-cell-sub">{{ $tx->purpose }}</span>
                            @endif
                            @if($tx->notes)
                                <span class="ui-cell-sub">{{ $tx->notes }}</span>
                            @endif
                        </td>
                        <td>{{ $tx->recordedBy?->name ?? 'Former user' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="7" title="No stock transactions yet." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $transactions->links() }}</x-slot:footer>
        </x-table>
    </div>

    <style>
        .consumable-show-page .ui-page-header { margin-bottom: 18px; }
        .consumable-hero-card {
            display: grid;
            grid-template-columns: minmax(0, 1fr) 230px;
            gap: 24px;
            align-items: center;
            padding: 24px 26px;
            margin-bottom: 24px;
            border-radius: 16px;
        }
        .consumable-hero-main {
            display: grid;
            gap: 14px;
            min-width: 0;
        }
        .consumable-hero-badges {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .consumable-hero-status {
            display: inline-flex;
            align-items: center;
            padding: 3px 10px;
            border-radius: 999px;
            font-size: 0.75rem;
            font-weight: 650;
        }
        .consumable-hero-status.is-healthy { background: var(--color-primary-soft); color: var(--color-primary-ink); }
        .consumable-hero-status.is-low { background: var(--color-warning-soft); color: var(--color-warning); }
        .consumable-hero-status.is-out { background: var(--color-danger-soft); color: var(--color-danger); }
        .consumable-hero-id {
            padding: 3px 9px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
            font-size: 0.74rem;
            font-weight: 600;
        }
        .consumable-hero-desc {
            margin: 0;
            color: var(--color-muted);
            font-size: 0.88rem;
            line-height: 1.45;
        }
        .consumable-meta-rail {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px 20px;
            padding-top: 14px;
            border-top: 1px solid var(--color-border);
        }
        .consumable-meta-rail > div {
            display: grid;
            gap: 3px;
            min-width: 0;
        }
        .consumable-meta-rail span {
            color: var(--color-subtle);
            font-size: 0.72rem;
            font-weight: 600;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .consumable-meta-rail strong {
            color: var(--color-ink);
            font-size: 0.88rem;
            font-weight: 600;
            font-variant-numeric: tabular-nums;
        }
        .consumable-hero-metric {
            display: grid;
            justify-items: end;
            gap: 4px;
            padding: 18px 20px;
            border: 1px solid var(--color-border);
            border-radius: 14px;
            background: var(--color-surface-muted);
            text-align: right;
        }
        .consumable-hero-metric-label {
            color: var(--color-muted);
            font-size: 0.7rem;
            font-weight: 700;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }
        .consumable-hero-metric-value {
            color: var(--color-primary);
            font-size: 1.85rem;
            font-weight: 750;
            letter-spacing: -0.03em;
            line-height: 1.1;
            font-variant-numeric: tabular-nums;
        }
        .consumable-hero-metric-value small {
            font-size: 0.92rem;
            font-weight: 600;
            color: var(--color-primary-ink);
        }
        .consumable-hero-metric-sub {
            color: var(--color-muted);
            font-size: 0.76rem;
            font-weight: 500;
        }

        .consumable-history-head {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 12px;
        }
        .consumable-history-head h2 {
            margin: 0;
            font-size: 1.08rem;
            letter-spacing: -0.02em;
        }
        .consumable-history-count {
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

        .consumable-history-table { border-radius: 14px; }
        .consumable-history-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .consumable-history-table .ui-table th,
        .consumable-history-table .ui-table td { padding: 12px 14px; }
        .consumable-tx-date,
        .consumable-tx-balance {
            white-space: nowrap;
            font-variant-numeric: tabular-nums;
        }
        .consumable-tx-type {
            display: inline-flex;
            align-items: center;
            padding: 3px 9px;
            border-radius: 999px;
            font-size: 0.74rem;
            font-weight: 650;
            white-space: nowrap;
        }
        .consumable-tx-type.is-in { background: var(--color-primary-soft); color: var(--color-primary-ink); }
        .consumable-tx-type.is-out { background: var(--color-surface-muted); color: var(--color-ink); border: 1px solid var(--color-border); }
        .consumable-tx-type.is-adjustment { background: var(--color-surface-muted); color: var(--color-muted); border: 1px solid var(--color-border); }
        .consumable-tx-change {
            font-weight: 750;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .consumable-tx-change.is-in { color: var(--color-primary-ink); }
        .consumable-tx-change.is-out { color: var(--color-ink); }
        .consumable-tx-change.is-adjustment { color: var(--color-muted); }
        .consumable-tx-ref {
            display: block;
            font-weight: 500;
            color: var(--color-ink);
        }

        @media (max-width: 900px) {
            .consumable-hero-card { grid-template-columns: 1fr; }
            .consumable-hero-metric { justify-items: start; text-align: left; }
            .consumable-meta-rail { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .consumable-meta-rail { grid-template-columns: 1fr; }
        }
    </style>
</x-layouts.app>
