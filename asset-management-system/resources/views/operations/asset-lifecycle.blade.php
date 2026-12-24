@php
    $hasFilters = collect($filters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty();
    $brandName = $asset->brandMaster?->name ?? $asset->brand;
    $purchaseDate = $asset->purchaseRecord?->purchaseMaster?->received_at ?? $asset->purchase_date;
@endphp

<x-layouts.app title="Asset lifecycle">
    <div class="ui-page lifecycle-page">
        <x-page-header title="Asset lifecycle">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ url()->previous() }}">
                    <x-icon name="chevron-left" /> Back
                </a>
            </x-slot:actions>
        </x-page-header>

        <section class="ui-card lifecycle-hero" aria-label="Current asset details">
            <div class="lifecycle-identity">
                <span class="lifecycle-asset-icon" aria-hidden="true"><x-icon name="assets" /></span>
                <div class="lifecycle-identity-text">
                    <h2>{{ $asset->name }}</h2>
                    <div class="lifecycle-sub-pills">
                        <span class="ui-code lifecycle-code-pill">{{ $asset->asset_code }}</span>
                        @if ($asset->category?->name)
                            <span class="asset-category-pill">{{ $asset->category->name }}</span>
                        @endif
                        @if ($asset->serial_number)
                            <span class="lifecycle-serial-pill ui-code">{{ $asset->serial_number }}</span>
                        @endif
                    </div>
                </div>
                <div class="lifecycle-state" aria-label="Status and condition">
                    <x-badge :status="$asset->display_status" />
                    <x-badge :status="$asset->condition" />
                </div>
            </div>

            <dl class="lifecycle-meta-grid">
                <div class="lifecycle-meta-tile">
                    <dt>Brand / Model</dt>
                    <dd>
                        <strong>{{ $brandName ?: '—' }}</strong>
                        @if ($asset->model)
                            <small>{{ $asset->model }}</small>
                        @endif
                    </dd>
                </div>
                <div class="lifecycle-meta-tile">
                    <dt>Assigned to</dt>
                    <dd><strong>{{ $asset->currentAssignment?->holderLabel() ?? 'Unassigned' }}</strong></dd>
                </div>
                <div class="lifecycle-meta-tile">
                    <dt>Location</dt>
                    <dd><strong>{{ $asset->location?->name ?? 'Unassigned' }}</strong></dd>
                </div>
                <div class="lifecycle-meta-tile">
                    <dt>Purchase date</dt>
                    <dd><strong class="lifecycle-num">{{ $purchaseDate?->format('M j, Y') ?? '—' }}</strong></dd>
                </div>
            </dl>
        </section>

        <form class="ui-card lifecycle-filters" method="GET" action="{{ route('assets.lifecycle', $asset) }}" aria-label="Filter timeline">
            <div class="lifecycle-filter-grid">
                <label class="ui-field">
                    <span class="ui-label">Event type</span>
                    <select class="ui-control" name="type">
                        <option value="">All events</option>
                        @foreach ($types as $type)
                            <option value="{{ $type }}" @selected(($filters['type'] ?? '') === $type)>{{ str($type)->replace('_', ' ')->title() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">From</span>
                    <input class="ui-control" type="date" name="from" value="{{ $filters['from'] ?? '' }}">
                </label>
                <label class="ui-field">
                    <span class="ui-label">To</span>
                    <input class="ui-control" type="date" name="to" value="{{ $filters['to'] ?? '' }}">
                </label>
                <label class="ui-field">
                    <span class="ui-label">User</span>
                    <select class="ui-control" name="user_id">
                        <option value="">All users</option>
                        @foreach ($users as $user)
                            <option value="{{ $user->id }}" @selected((string) ($filters['user_id'] ?? '') === (string) $user->id)>{{ $user->name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Status</span>
                    <select class="ui-control" name="status">
                        <option value="">All statuses</option>
                        @foreach (['available', 'assigned', 'disposed'] as $status)
                            <option value="{{ $status }}" @selected(($filters['status'] ?? '') === $status)>{{ str($status)->headline() }}</option>
                        @endforeach
                    </select>
                </label>
                <div class="lifecycle-filter-actions">
                    <button class="ui-btn ui-btn-primary" type="submit">Filter</button>
                    @if ($hasFilters)
                        <a class="ui-btn ui-btn-ghost" href="{{ route('assets.lifecycle', $asset) }}">Clear</a>
                    @endif
                </div>
            </div>
        </form>

        <section class="ui-card lifecycle-panel" aria-labelledby="timeline-title">
            <div class="lifecycle-panel-head">
                <div class="lifecycle-panel-title">
                    <h2 id="timeline-title">Asset activities</h2>
                    <span class="lifecycle-count-pill">{{ number_format($events->total()) }}</span>
                </div>
            </div>

            @if ($events->isNotEmpty())
                <div class="lifecycle-timeline">
                    @foreach ($events as $event)
                        @php
                            $type = $event['type'] ?? '';
                            $eventIcon = match (true) {
                                $type === 'purchased' => 'purchases',
                                $type === 'registered' => 'assets',
                                str_contains($type, 'transfer') => 'transfers',
                                str_contains($type, 'return') => 'returns',
                                str_contains($type, 'assign') => 'assignments',
                                str_starts_with($type, 'maintenance_') => 'maintenance',
                                str_contains($type, 'dispos') => 'disposals',
                                str_contains($type, 'verified') => 'inspection',
                                $type === 'status_changed' => 'status',
                                default => 'history',
                            };
                            $eventTone = match (true) {
                                in_array($type, ['purchased', 'registered'], true) => 'ui-tone-success',
                                str_starts_with($type, 'maintenance_') => 'ui-tone-warning',
                                str_contains($type, 'dispos') => 'ui-tone-danger',
                                str_contains($type, 'assign') || str_contains($type, 'transfer') => 'ui-tone-primary',
                                default => 'ui-tone-info',
                            };
                            $detailParts = array_filter($event['details'] ?? []);
                        @endphp
                        <article class="lifecycle-event">
                            <div class="lifecycle-rail" aria-hidden="true">
                                <span class="lifecycle-dot {{ $eventTone }}"><x-icon :name="$eventIcon" /></span>
                                @if (! $loop->last)
                                    <span class="lifecycle-line"></span>
                                @endif
                            </div>
                            <div class="lifecycle-event-body">
                                <div class="lifecycle-event-head">
                                    <h3>{{ $event['title'] }}</h3>
                                    <time datetime="{{ $event['date']?->toDateString() }}">{{ $event['date']?->format('M j, Y') ?? '—' }}</time>
                                </div>
                                @if (! empty($event['description']))
                                    <p class="lifecycle-event-desc">{{ $event['description'] }}</p>
                                @endif
                                <div class="lifecycle-event-footer">
                                    @if (! empty($event['user']))
                                        <span class="lifecycle-actor">
                                            <x-icon name="profile" /> {{ $event['user'] }}
                                        </span>
                                    @endif
                                    @foreach ($detailParts as $detail)
                                        <span class="lifecycle-detail-chip">{{ $detail }}</span>
                                    @endforeach
                                </div>
                            </div>
                        </article>
                    @endforeach
                </div>
            @else
                <x-empty-state title="No lifecycle events match these filters." icon="history" />
            @endif

            @if ($events->hasPages())
                <div class="lifecycle-pagination">{{ $events->links() }}</div>
            @endif
        </section>
    </div>

    <style>
        .lifecycle-page { gap: 14px; }
        .lifecycle-page .ui-page-header { margin-bottom: 0; }

        .lifecycle-hero {
            padding: 0;
            border-radius: 14px;
            overflow: hidden;
        }
        .lifecycle-identity {
            display: flex;
            align-items: center;
            gap: 14px;
            padding: 18px 20px;
            border-bottom: 1px solid var(--color-border);
            background: linear-gradient(110deg, var(--color-primary-soft), transparent 70%);
        }
        .lifecycle-asset-icon {
            display: grid;
            place-items: center;
            flex: 0 0 46px;
            height: 46px;
            border: 1px solid color-mix(in srgb, var(--color-primary) 22%, var(--color-border));
            border-radius: 12px;
            color: var(--color-primary);
            background: var(--color-surface);
        }
        .lifecycle-asset-icon .icon { width: 22px; height: 22px; }
        .lifecycle-identity-text {
            min-width: 0;
            display: grid;
            gap: 6px;
        }
        .lifecycle-identity h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 1.18rem;
            font-weight: 700;
            line-height: 1.25;
            letter-spacing: -0.02em;
            overflow-wrap: anywhere;
        }
        .lifecycle-sub-pills {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .lifecycle-code-pill,
        .lifecycle-serial-pill {
            padding: 2px 8px;
            border: 1px solid var(--color-border);
            border-radius: 6px;
            background: var(--color-surface);
            color: var(--color-muted);
            font-size: 0.74rem;
            font-weight: 600;
        }
        .lifecycle-state {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-left: auto;
            padding-left: 12px;
        }

        .lifecycle-meta-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin: 0;
            padding: 14px 20px 16px;
        }
        .lifecycle-meta-tile {
            display: grid;
            gap: 2px;
            align-content: start;
            padding: 10px 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .lifecycle-meta-tile dt {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .lifecycle-meta-tile dd {
            margin: 0;
            display: grid;
            gap: 1px;
        }
        .lifecycle-meta-tile strong {
            color: var(--color-ink);
            font-size: 0.88rem;
            font-weight: 650;
            overflow-wrap: anywhere;
        }
        .lifecycle-meta-tile small {
            color: var(--color-muted);
            font-size: 0.74rem;
        }
        .lifecycle-num { font-variant-numeric: tabular-nums; }

        .lifecycle-filters {
            padding: 14px 16px;
            border-radius: 14px;
        }
        .lifecycle-filter-grid {
            display: grid;
            grid-template-columns: repeat(5, minmax(0, 1fr)) auto;
            align-items: end;
            gap: 10px;
        }
        .lifecycle-filter-grid .ui-field {
            margin: 0;
            min-width: 0;
        }
        .lifecycle-filter-grid .ui-label {
            font-size: 0.72rem;
            color: var(--color-muted);
            margin-bottom: 4px;
        }
        .lifecycle-filter-grid .ui-control {
            height: 36px;
            font-size: 0.84rem;
        }
        .lifecycle-filter-actions {
            display: flex;
            align-items: center;
            gap: 6px;
        }

        .lifecycle-panel {
            padding: 18px 20px;
            border-radius: 14px;
        }
        .lifecycle-panel-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
        }
        .lifecycle-panel-title {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .lifecycle-panel-title h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 1rem;
            font-weight: 650;
            letter-spacing: -0.015em;
        }
        .lifecycle-count-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 9px;
            border-radius: 999px;
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-size: 0.74rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }

        .lifecycle-timeline {
            display: grid;
        }
        .lifecycle-event {
            display: grid;
            grid-template-columns: 32px minmax(0, 1fr);
            gap: 14px;
        }
        .lifecycle-rail {
            display: flex;
            flex-direction: column;
            align-items: center;
        }
        .lifecycle-dot {
            display: grid;
            place-items: center;
            width: 32px;
            height: 32px;
            border-radius: 10px;
            color: var(--tone, var(--color-primary));
            background: var(--tone-soft, var(--color-primary-soft));
            flex: none;
        }
        .lifecycle-dot .icon { width: 15px; height: 15px; }
        .lifecycle-line {
            width: 2px;
            flex: 1;
            min-height: 16px;
            margin: 5px 0;
            border-radius: 2px;
            background: var(--color-border);
        }
        .lifecycle-event-body {
            min-width: 0;
            padding: 2px 0 18px;
        }
        .lifecycle-event:last-child .lifecycle-event-body { padding-bottom: 2px; }
        .lifecycle-event-head {
            display: flex;
            align-items: baseline;
            justify-content: space-between;
            gap: 12px;
        }
        .lifecycle-event-head h3 {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.92rem;
            font-weight: 650;
        }
        .lifecycle-event-head time {
            color: var(--color-muted);
            font-size: 0.76rem;
            font-variant-numeric: tabular-nums;
            white-space: nowrap;
        }
        .lifecycle-event-desc {
            margin: 4px 0 0;
            color: var(--color-muted);
            font-size: 0.85rem;
            line-height: 1.45;
        }
        .lifecycle-event-footer {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
            margin-top: 8px;
        }
        .lifecycle-actor {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 2px 8px;
            border-radius: 999px;
            background: var(--color-surface-muted);
            border: 1px solid var(--color-border);
            color: var(--color-ink);
            font-size: 0.74rem;
            font-weight: 600;
        }
        .lifecycle-actor .icon { width: 12px; height: 12px; color: var(--color-muted); }
        .lifecycle-detail-chip {
            padding: 2px 8px;
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-size: 0.74rem;
        }
        .lifecycle-pagination {
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px solid var(--color-border);
        }

        @media (max-width: 1020px) {
            .lifecycle-meta-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .lifecycle-filter-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .lifecycle-identity { flex-wrap: wrap; padding: 16px; }
            .lifecycle-state { width: 100%; margin-left: 0; padding-left: 0; }
            .lifecycle-meta-grid,
            .lifecycle-filter-grid { grid-template-columns: 1fr; }
            .lifecycle-event-head { flex-direction: column; gap: 2px; }
        }
    </style>
</x-layouts.app>
