@php
    $requester = $assetRequest->requester;
    $roleLabel = match ($requesterRole) {
        \App\Models\User::ROLE_EMPLOYEE => 'Employee',
        \App\Models\User::ROLE_MANAGER => 'Manager',
        default => \Illuminate\Support\Str::headline($requesterRole ?? 'Unknown'),
    };
    $canReviewPending = $canManage && $assetRequest->status === 'pending';
    $canFulfillLegacy = $canManage && $assetRequest->status === 'approved' && ! $assetRequest->fulfilled_asset_id;
    $backRoute = $canManage
        ? route('operations.requests')
        : ($requesterRole === \App\Models\User::ROLE_EMPLOYEE ? route('employee.requests') : route('operations.my-requests'));
@endphp

<x-layouts.app :title="'Asset request #'.$assetRequest->id" section="Asset requests">
    <div class="ui-page req-detail-page">
        <x-page-header :title="'Asset request #'.$assetRequest->id">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ $backRoute }}">
                    <x-icon name="arrow-left" /> Back
                </a>
                @if ($canReviewPending && $availableAssets->isNotEmpty())
                    <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="approve-request">
                        <x-icon name="check" /> Approve &amp; assign
                    </button>
                @endif
                @if ($canReviewPending)
                    <button class="ui-btn ui-btn-danger" type="button" data-dialog-open="cancel-request">
                        <x-icon name="x" /> Cancel request
                    </button>
                @elseif ($canFulfillLegacy)
                    <button class="ui-btn ui-btn-primary" type="button" data-dialog-open="fulfill-request">
                        <x-icon name="check" /> Assign asset
                    </button>
                @endif
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card req-hero" aria-label="Request summary">
            <div class="req-hero-top">
                <div class="req-hero-badges">
                    <x-badge :status="$assetRequest->status" />
                    <span class="asset-category-pill">{{ $assetRequest->category?->name ?? '—' }}</span>
                </div>
                <span class="req-hero-date">{{ $assetRequest->created_at?->format('M j, Y · H:i') }}</span>
            </div>

            <div class="req-meta-grid">
                <div class="req-meta-item">
                    <span>Requester</span>
                    <strong>{{ $requester?->name ?? 'Former user' }}</strong>
                    <small>
                        {{ $requester?->employee?->job_title_label ?? $roleLabel }}
                        @if ($requester?->employee?->job_title_label) · {{ $roleLabel }} @endif
                        @if ($requester?->employee?->employee_code) · {{ $requester->employee->employee_code }} @endif
                    </small>
                </div>

                <div class="req-meta-item">
                    <span>Department</span>
                    <strong>{{ $assetRequest->department?->name ?? '—' }}</strong>
                </div>

                <div class="req-meta-item">
                    <span>Requested item</span>
                    <strong>{{ $assetRequest->category?->name ?? '—' }}</strong>
                </div>

                <div class="req-meta-item">
                    <span>Decision</span>
                    @if ($assetRequest->status === 'cancelled')
                        <strong>Cancelled by {{ $assetRequest->cancelledBy?->name ?? '—' }}</strong>
                        <small>{{ $assetRequest->cancelled_at?->format('M j, Y · H:i') ?? '—' }}</small>
                    @elseif (in_array($assetRequest->status, ['approved', 'fulfilled'], true))
                        <strong>Approved by {{ $assetRequest->reviewedBy?->name ?? '—' }}</strong>
                        <small>
                            @if ($assetRequest->fulfilledAsset)
                                {{ $assetRequest->fulfilledAsset->asset_code }} · {{ $assetRequest->fulfilledAsset->name }}
                            @else
                                Awaiting assignment
                            @endif
                        </small>
                    @else
                        <strong>Waiting for review</strong>
                    @endif
                </div>
            </div>

            <div class="req-reason-box">
                <span>Request reason</span>
                <p>{{ $assetRequest->business_reason }}</p>
            </div>

            @if ($assetRequest->status === 'cancelled' && $assetRequest->cancellation_reason)
                <div class="req-reason-box is-danger">
                    <span>Cancellation reason</span>
                    <p>{{ $assetRequest->cancellation_reason }}</p>
                </div>
            @elseif ($assetRequest->reviewer_remarks)
                <div class="req-reason-box is-info">
                    <span>Approval remarks</span>
                    <p>{{ $assetRequest->reviewer_remarks }}</p>
                </div>
            @endif
        </section>

        <nav class="req-tabs" role="tablist" aria-label="Request details sections" data-req-tabs>
            <button type="button" role="tab" class="req-tab is-active" data-tab-btn="assigned" aria-selected="true">
                Requester's assigned assets
                <span class="req-count-pill">{{ number_format($assignedAssets->count()) }}</span>
            </button>
            @if ($canReviewPending || $canFulfillLegacy)
                <button type="button" role="tab" class="req-tab" data-tab-btn="available" aria-selected="false">
                    Available {{ $assetRequest->category?->name ?? 'matching' }} assets
                    <span class="req-count-pill">{{ number_format($availableAssets->count()) }}</span>
                </button>
            @endif
            <button type="button" role="tab" class="req-tab" data-tab-btn="history" aria-selected="false">
                Request history
                <span class="req-count-pill">{{ number_format($assetRequest->history->count()) }}</span>
            </button>
        </nav>

        <section role="tabpanel" data-tab-panel="assigned">
            <x-table caption="Assets currently assigned to requester" class="req-table">
                <thead>
                    <tr>
                        <th>Asset</th>
                        <th>Item</th>
                        <th>Brand / Model</th>
                        <th>Serial</th>
                        <th>Assigned</th>
                        <th>Condition</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assignedAssets as $asset)
                        <tr>
                            <td>
                                <span class="ui-cell-main">{{ $asset->name }}</span>
                                <span class="ui-cell-sub ui-code">{{ $asset->asset_code }}</span>
                            </td>
                            <td><span class="asset-category-pill">{{ $asset->category?->name ?? '—' }}</span></td>
                            <td>{{ collect([$asset->brand, $asset->model])->filter()->implode(' · ') ?: '—' }}</td>
                            <td><span class="ui-code">{{ $asset->serial_number ?? '—' }}</span></td>
                            <td class="req-date">{{ $asset->currentAssignment?->assigned_at?->format('M j, Y') ?? '—' }}</td>
                            <td><x-badge :status="$asset->condition" /></td>
                            <td><x-badge :status="$asset->display_status" /></td>
                        </tr>
                    @empty
                        <x-table.empty colspan="7" title="No assets are currently assigned to this requester." />
                    @endforelse
                </tbody>
            </x-table>
        </section>

        @if ($canReviewPending || $canFulfillLegacy)
            <section role="tabpanel" data-tab-panel="available" hidden>
                <x-table caption="Available assets matching requested item" class="req-table">
                    <thead>
                        <tr>
                            <th>Asset</th>
                            <th>Item</th>
                            <th>Brand / Model</th>
                            <th>Serial</th>
                            <th>Condition</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($availableAssets as $asset)
                            <tr>
                                <td>
                                    <span class="ui-cell-main">{{ $asset->name }}</span>
                                    <span class="ui-cell-sub ui-code">{{ $asset->asset_code }}</span>
                                </td>
                                <td><span class="asset-category-pill">{{ $asset->category?->name ?? '—' }}</span></td>
                                <td>{{ collect([$asset->brand, $asset->model])->filter()->implode(' · ') ?: '—' }}</td>
                                <td><span class="ui-code">{{ $asset->serial_number ?? '—' }}</span></td>
                                <td><x-badge :status="$asset->condition" /></td>
                                <td><x-badge :status="$asset->display_status" /></td>
                            </tr>
                        @empty
                            <x-table.empty colspan="6" title="No matching assets are currently available." />
                        @endforelse
                    </tbody>
                </x-table>
            </section>
        @endif

        <section role="tabpanel" data-tab-panel="history" hidden>
            <x-table caption="Asset request audit history" class="req-table">
                <thead>
                    <tr>
                        <th>Date</th>
                        <th>Action</th>
                        <th>Status change</th>
                        <th>Performed by</th>
                        <th>Asset</th>
                        <th>Remarks</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($assetRequest->history as $entry)
                        <tr>
                            <td class="req-date">{{ $entry->created_at?->format('M j, Y · H:i') }}</td>
                            <td><strong>{{ \Illuminate\Support\Str::headline($entry->action) }}</strong></td>
                            <td>
                                {{ $entry->previous_status ? \Illuminate\Support\Str::headline($entry->previous_status).' → ' : '' }}{{ \Illuminate\Support\Str::headline($entry->new_status) }}
                            </td>
                            <td>{{ $entry->performedBy?->name ?? 'System' }}</td>
                            <td>
                                @if ($entry->asset)
                                    <span class="ui-cell-main">{{ $entry->asset->name }}</span>
                                    <span class="ui-cell-sub ui-code">{{ $entry->asset->asset_code }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            <td>{{ $entry->remarks ?: '—' }}</td>
                        </tr>
                    @empty
                        <x-table.empty colspan="6" title="No history entries yet." />
                    @endforelse
                </tbody>
            </x-table>
        </section>
    </div>

    @if ($canReviewPending)
        @if ($availableAssets->isNotEmpty())
            <x-dialog-form id="approve-request" class="asset-action-form" title="Approve & assign asset" :action="route('operations.requests.review', $assetRequest)" method="PUT" submit="Approve & assign">
                <input type="hidden" name="decision" value="approve">
                <div class="asset-action-target ui-field-full">
                    <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="check-circle" /></span>
                    <div class="asset-action-target-meta">
                        <span>Request #{{ $assetRequest->id }} · {{ $assetRequest->category?->name }}</span>
                        <strong>{{ $requester?->name ?? 'Requester' }}</strong>
                    </div>
                </div>
                <x-form.field scope="approve-request" name="asset_id" label="Available asset" type="select" data-searchable :options="$availableAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' · '.$asset->name])->all()" placeholder="Select matching asset" required :wide="true" />
                <x-form.field scope="approve-request" name="reviewer_remarks" label="Approval remarks" type="textarea" rows="3" placeholder="Optional remarks" maxlength="5000" :wide="true" />
            </x-dialog-form>
        @endif

        <x-dialog-form id="cancel-request" class="asset-action-form" title="Cancel asset request" :action="route('operations.requests.review', $assetRequest)" method="PUT" submit="Cancel request" submit-tone="danger">
            <input type="hidden" name="decision" value="cancel">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon is-danger" aria-hidden="true"><x-icon name="alert" /></span>
                <div class="asset-action-target-meta">
                    <span>Cancel request #{{ $assetRequest->id }}</span>
                    <strong>{{ $requester?->name ?? 'Requester' }} · {{ $assetRequest->category?->name }}</strong>
                </div>
            </div>
            <x-form.field scope="cancel-request" name="cancellation_reason" label="Cancellation reason" type="textarea" rows="3" minlength="5" maxlength="5000" required :wide="true" placeholder="Explain why this request is being cancelled" />
        </x-dialog-form>
    @elseif ($canFulfillLegacy)
        <x-dialog-form id="fulfill-request" class="asset-action-form" title="Assign asset" :action="route('operations.requests.fulfill', $assetRequest)" submit="Assign asset">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon" aria-hidden="true"><x-icon name="assignments" /></span>
                <div class="asset-action-target-meta">
                    <span>Approved request #{{ $assetRequest->id }}</span>
                    <strong>{{ $requester?->name ?? 'Requester' }} · {{ $assetRequest->category?->name }}</strong>
                </div>
            </div>
            <x-form.field scope="fulfill-request" name="asset_id" label="Available asset" type="select" data-searchable :options="$availableAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' · '.$asset->name])->all()" placeholder="Select matching asset" required :wide="true" />
        </x-dialog-form>
    @endif

    <style>
        .req-detail-page .ui-page-header { margin-bottom: 12px; }

        .req-hero {
            display: grid;
            gap: 10px;
            padding: 14px 16px;
            margin-bottom: 14px;
            border-radius: 14px;
        }
        .req-hero-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }
        .req-hero-badges {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .req-hero-date {
            color: var(--color-muted);
            font-size: 0.8rem;
            font-variant-numeric: tabular-nums;
        }

        .req-meta-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
        }
        .req-meta-item {
            display: grid;
            gap: 2px;
            align-content: start;
            padding: 9px 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .req-meta-item span {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .req-meta-item strong {
            color: var(--color-ink);
            font-size: 0.86rem;
            font-weight: 650;
        }
        .req-meta-item small {
            color: var(--color-muted);
            font-size: 0.74rem;
        }

        .req-reason-box {
            display: grid;
            gap: 2px;
            padding: 9px 12px;
            border: 1px solid var(--color-border);
            border-left: 3px solid var(--color-primary);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .req-reason-box.is-danger {
            border-left-color: var(--color-danger);
            background: var(--color-danger-soft);
        }
        .req-reason-box.is-info {
            border-left-color: var(--color-success);
        }
        .req-reason-box span {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .req-reason-box p {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.85rem;
            line-height: 1.45;
            white-space: pre-line;
        }

        .req-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 12px;
        }
        .req-tab {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            padding: 7px 13px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface);
            color: var(--color-muted);
            font: inherit;
            font-size: 0.82rem;
            font-weight: 550;
            cursor: pointer;
            transition: border-color 140ms ease, background-color 140ms ease, color 140ms ease;
        }
        .req-tab:hover {
            border-color: var(--color-primary);
            color: var(--color-ink);
        }
        .req-tab.is-active {
            border-color: var(--color-primary);
            background: var(--color-primary-soft);
            color: var(--color-primary-ink);
            font-weight: 650;
        }
        .req-count-pill {
            display: inline-flex;
            align-items: center;
            padding: 1px 8px;
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-size: 0.72rem;
            font-weight: 700;
            font-variant-numeric: tabular-nums;
        }
        .req-tab.is-active .req-count-pill {
            background: rgb(255 255 255 / 72%);
            color: var(--color-primary-ink);
        }

        .req-table { border-radius: 14px; }
        .req-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .req-table .ui-table th,
        .req-table .ui-table td { padding: 9px 12px; }
        .req-date {
            font-variant-numeric: tabular-nums;
            color: var(--color-muted);
            white-space: nowrap;
        }

        @media (max-width: 960px) {
            .req-meta-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 560px) {
            .req-meta-grid { grid-template-columns: 1fr; }
        }
    </style>

    <script>
        (() => {
            const nav = document.querySelector('[data-req-tabs]');
            if (!nav) return;
            const buttons = Array.from(nav.querySelectorAll('[data-tab-btn]'));
            const panels = Array.from(document.querySelectorAll('[data-tab-panel]'));
            buttons.forEach((btn) => {
                btn.addEventListener('click', () => {
                    const tab = btn.dataset.tabBtn;
                    buttons.forEach((b) => {
                        const active = b.dataset.tabBtn === tab;
                        b.classList.toggle('is-active', active);
                        b.setAttribute('aria-selected', active ? 'true' : 'false');
                    });
                    panels.forEach((p) => {
                        p.hidden = p.dataset.tabPanel !== tab;
                    });
                });
            });
        })();
    </script>
</x-layouts.app>
