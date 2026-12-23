@php
    $selectedAssetId = request('asset_id');
    $hasSelectedAsset = $selectedAssetId && $assets->contains('id', (int) $selectedAssetId);
    $initialTab = match (true) {
        request()->has('activities_page') => 'activities',
        request()->has('status_history_page') => 'status-changes',
        default => 'assignments',
    };
@endphp

<div class="history-page">
    <x-page-header :title="$pageTitle">
        <x-slot:actions>
            @if ($hasSelectedAsset)
                <a class="ui-btn ui-btn-primary" href="{{ route('assets.lifecycle', $selectedAssetId) }}">
                    <x-icon name="history" /> View lifecycle
                </a>
            @endif
        </x-slot:actions>
    </x-page-header>

    <x-flash-messages />

    <section class="ui-card history-control-bar" aria-label="Filter and switch asset history">
        <form class="history-filter-form" method="GET" action="{{ route('operations.history') }}">
            <div class="history-filter-select">
                <x-form.field
                    name="asset_id"
                    label="Filter by asset"
                    type="select"
                    id="filter-asset"
                    data-searchable
                    :options="$assets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' — '.$asset->name])->all()"
                    placeholder="All assets"
                    :value="$selectedAssetId"
                />
            </div>
            <div class="history-filter-actions">
                <button class="ui-btn ui-btn-primary" type="submit">Filter</button>
                @if ($selectedAssetId)
                    <a class="ui-btn ui-btn-ghost" href="{{ route('operations.history') }}">Clear</a>
                @endif
            </div>
        </form>

        <nav class="history-tabs" role="tablist" aria-label="History sections" data-history-tabs data-initial-tab="{{ $initialTab }}">
            <button type="button" role="tab" class="history-tab" data-tab-btn="assignments" aria-controls="history-panel-assignments">
                Assignments &amp; transfers
                <span class="history-tab-count">{{ number_format($assignmentHistory->total()) }}</span>
            </button>
            <button type="button" role="tab" class="history-tab" data-tab-btn="activities" aria-controls="history-panel-activities">
                Activity history
                <span class="history-tab-count">{{ number_format($activities->total()) }}</span>
            </button>
            <button type="button" role="tab" class="history-tab" data-tab-btn="status-changes" aria-controls="history-panel-status-changes">
                Status &amp; condition
                <span class="history-tab-count">{{ number_format($statusHistories->total()) }}</span>
            </button>
        </nav>
    </section>

    <section id="history-panel-assignments" role="tabpanel" data-tab-panel="assignments">
        <x-table caption="Assignment and transfer history">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Asset</th>
                    <th>Movement</th>
                    <th>State</th>
                    <th>Performed by / reason</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($assignmentHistory as $assignment)
                    @php
                        $stateLabel = ! $assignment->closed_at
                            ? 'Active'
                            : ($assignment->nextAssignments->isNotEmpty()
                                ? 'Transferred out'
                                : ($assignment->assetReturn ? 'Returned' : 'Closed'));
                        $stateTone = match ($stateLabel) {
                            'Active' => 'primary',
                            'Transferred out' => 'info',
                            'Returned' => 'success',
                            default => 'neutral',
                        };
                    @endphp
                    <tr>
                        <td>
                            <span class="ui-cell-main history-date">{{ $assignment->assigned_at?->format('M j, Y') }}</span>
                            <span class="ui-cell-sub history-date">{{ $assignment->assigned_at?->format('H:i') }}</span>
                        </td>
                        <td>
                            @if ($assignment->asset)
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $assignment->asset_id) }}">{{ $assignment->asset->name }}</a>
                                <span class="ui-cell-sub ui-code">{{ $assignment->asset->asset_code }}</span>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <span class="ui-cell-main">{{ $assignment->historyDescription() }}</span>
                            <span class="ui-cell-sub">{{ $assignment->source_action === 'TRANSFER' ? 'Transfer' : 'Initial assignment' }}</span>
                        </td>
                        <td><x-badge :tone="$stateTone">{{ $stateLabel }}</x-badge></td>
                        <td>
                            <span class="ui-cell-main">{{ $assignment->assignedBy?->name ?? 'System' }}</span>
                            @if ($assignment->transfer_reason)
                                <span class="ui-cell-sub">{{ $assignment->transfer_reason }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" title="No assignments or transfers found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $assignmentHistory->links() }}</x-slot:footer>
        </x-table>
    </section>

    <section id="history-panel-activities" role="tabpanel" data-tab-panel="activities" hidden>
        <x-table caption="Asset activity history">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Asset</th>
                    <th>Event</th>
                    <th>Reference</th>
                    <th>State change</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($activities as $activity)
                    <tr>
                        <td>
                            <span class="ui-cell-main history-date">{{ $activity->occurred_at?->format('M j, Y') }}</span>
                            <span class="ui-cell-sub history-date">{{ $activity->occurred_at?->format('H:i') }}</span>
                        </td>
                        <td>
                            @if ($activity->asset)
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $activity->asset_id) }}">{{ $activity->asset->name }}</a>
                                <span class="ui-cell-sub ui-code">{{ $activity->asset->asset_code }}</span>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <span class="ui-cell-main">{{ ucfirst(str_replace('_', ' ', $activity->action_type)) }}</span>
                            <span class="ui-cell-sub">{{ $activity->user?->name ?? 'System' }}</span>
                        </td>
                        <td><span class="ui-code">{{ $activity->referenceLabel() }}</span></td>
                        <td>
                            @if ($activity->previous_status || $activity->new_status)
                                <span class="ui-cell-main">
                                    {{ $activity->previous_status ? str($activity->previous_status)->headline() : '—' }}
                                    →
                                    {{ $activity->new_status ? str($activity->new_status)->headline() : '—' }}
                                </span>
                            @else
                                <span class="ui-cell-main">—</span>
                            @endif
                            @if ($activity->previous_condition || $activity->new_condition)
                                <span class="ui-cell-sub">
                                    {{ $activity->previous_condition ? ucfirst(str_replace('_', ' ', $activity->previous_condition)) : '—' }}
                                    →
                                    {{ $activity->new_condition ? ucfirst(str_replace('_', ' ', $activity->new_condition)) : '—' }}
                                </span>
                            @endif
                        </td>
                        <td>
                            {{ \App\Support\ActivityText::description($activity->description, $activity->details) }}
                            @php($detailParts = \App\Support\ActivityText::details($activity->details))
                            @if ($detailParts)
                                <span class="ui-cell-sub">{{ implode(' · ', $detailParts) }}</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <x-table.empty colspan="6" title="No activity events match this filter." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $activities->links() }}</x-slot:footer>
        </x-table>
    </section>

    <section id="history-panel-status-changes" role="tabpanel" data-tab-panel="status-changes" hidden>
        <x-table caption="Status and condition changes">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Asset</th>
                    <th>Before</th>
                    <th>After</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($statusHistories as $history)
                    <tr>
                        <td>
                            <span class="ui-cell-main history-date">{{ $history->changed_at?->format('M j, Y') }}</span>
                            <span class="ui-cell-sub">{{ $history->changed_at?->format('H:i') }} · {{ $history->changedBy?->name ?? 'System' }}</span>
                        </td>
                        <td>
                            @if ($history->asset)
                                <a class="ui-cell-main" href="{{ route('assets.lifecycle', $history->asset_id) }}">{{ $history->asset->name }}</a>
                                <span class="ui-cell-sub ui-code">{{ $history->asset->asset_code }}</span>
                            @else
                                —
                            @endif
                        </td>
                        <td>
                            <div class="history-state-pair">
                                @if ($history->old_status)
                                    <x-badge :status="$history->old_status" />
                                @else
                                    <span>—</span>
                                @endif
                                @if ($history->old_condition)
                                    <span class="ui-cell-sub">{{ ucfirst(str_replace('_', ' ', $history->old_condition)) }}</span>
                                @endif
                            </div>
                        </td>
                        <td>
                            <div class="history-state-pair">
                                <x-badge :status="$history->new_status" />
                                @if ($history->new_condition)
                                    <span class="ui-cell-sub">{{ ucfirst(str_replace('_', ' ', $history->new_condition)) }}</span>
                                @endif
                            </div>
                        </td>
                        <td>{{ $history->remarks ?: '—' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" title="No status or condition changes found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $statusHistories->links() }}</x-slot:footer>
        </x-table>
    </section>
</div>

<style>
    .history-filter-select .ui-field { margin: 0; }
    .history-tabs {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
        margin: 0;
    }
    .history-tab {
        display: inline-flex;
        align-items: center;
        gap: 8px;
        padding: 8px 14px;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface);
        color: var(--color-muted);
        font: inherit;
        font-size: 0.83rem;
        font-weight: 550;
        cursor: pointer;
        transition: border-color 140ms ease, background-color 140ms ease, color 140ms ease;
    }
    .history-tab:hover {
        border-color: var(--color-primary);
        color: var(--color-ink);
    }
    .history-tab.is-active {
        border-color: var(--color-primary);
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-weight: 650;
    }
    .history-tab-count {
        padding: 1px 8px;
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-muted);
        font-size: 0.72rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .history-tab.is-active .history-tab-count {
        background: rgb(255 255 255 / 72%);
        color: var(--color-primary-ink);
    }

    .history-date {
        font-variant-numeric: tabular-nums;
        white-space: nowrap;
    }
    .history-state-pair {
        display: grid;
        gap: 3px;
        justify-items: start;
    }
</style>

<script>
    (() => {
        const nav = document.querySelector('[data-history-tabs]');
        if (!nav) return;

        const buttons = Array.from(nav.querySelectorAll('[data-tab-btn]'));
        const panels = Array.from(document.querySelectorAll('[data-tab-panel]'));
        const validTabs = new Set(buttons.map((b) => b.dataset.tabBtn));

        const activate = (tab, updateHash = false) => {
            if (!validTabs.has(tab)) tab = 'assignments';
            buttons.forEach((btn) => {
                const active = btn.dataset.tabBtn === tab;
                btn.classList.toggle('is-active', active);
                btn.setAttribute('aria-selected', active ? 'true' : 'false');
            });
            panels.forEach((panel) => {
                panel.hidden = panel.dataset.tabPanel !== tab;
            });
            if (updateHash && window.history?.replaceState) {
                window.history.replaceState(null, '', `#${tab}`);
            }
        };

        const hashTab = window.location.hash.replace('#', '');
        const initial = validTabs.has(hashTab) ? hashTab : nav.dataset.initialTab;
        activate(initial, false);

        buttons.forEach((btn) => {
            btn.addEventListener('click', () => activate(btn.dataset.tabBtn, true));
        });
    })();
</script>
