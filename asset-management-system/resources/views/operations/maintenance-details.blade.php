@php
    $record = $maintenanceRecord;
    $isTech = auth()->user()->role?->slug === \App\Models\User::ROLE_IT_TECHNICIAN;
    $backRoute = ($canManage || $isTech) ? route('operations.maintenance') : route('operations.my-maintenance');
    $problemTypeLabel = $record->problemTypeLabel();
    $hasRepairSummary = $record->repair_description || $record->technical_notes || $record->replaced_parts || $record->returned_at || $record->received_at || $record->handover_remarks;
@endphp

<x-layouts.app title="Maintenance #{{ $record->id }}" section="Maintenance">
    <div class="ui-page maint-detail-page">
        <x-page-header :title="'Maintenance #'.$record->id">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ $backRoute }}">
                    <x-icon name="arrow-left" /> Back
                </a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        <section class="ui-card maint-hero" aria-label="Maintenance summary">
            <div class="maint-hero-top">
                <div class="maint-hero-badges">
                    <x-badge :status="$record->status">{{ $record->statusLabel() }}</x-badge>
                    @if ($record->asset)
                        <x-badge :status="$record->asset->status" />
                    @endif
                    @if ($record->asset?->category?->name)
                        <span class="asset-category-pill">{{ $record->asset->category->name }}</span>
                    @endif
                    @if ($problemTypeLabel)
                        <span class="maint-type-pill">{{ $problemTypeLabel }}</span>
                    @endif
                </div>
                <span class="maint-hero-date">Submitted {{ $record->reported_at?->format('M j, Y · H:i') ?? '—' }}</span>
            </div>

            <div class="maint-meta-grid">
                <div class="maint-meta-item">
                    <span>Asset</span>
                    <strong>{{ $record->asset?->name ?? '—' }}</strong>
                    @if ($record->asset?->asset_code)
                        <small class="ui-code">{{ $record->asset->asset_code }}</small>
                    @endif
                </div>

                <div class="maint-meta-item">
                    <span>Requester</span>
                    <strong>{{ $record->createdBy?->name ?? '—' }}</strong>
                    <small>
                        {{ $record->createdBy?->employee?->job_title_label ?? $record->createdBy?->role?->name }}
                        @if ($record->createdBy?->employee?->job_title_label && $record->createdBy?->role?->name)
                            · {{ $record->createdBy->role->name }}
                        @endif
                        @if ($record->createdBy?->employee?->department?->name)
                            · {{ $record->createdBy->employee->department->name }}
                        @endif
                    </small>
                </div>

                <div class="maint-meta-item">
                    <span>Reviewed / handled by</span>
                    <strong>{{ $record->approvedBy?->name ?? $record->receivedBy?->name ?? 'Pending review' }}</strong>
                    @if ($record->completed_at)
                        <small>Completed {{ $record->completed_at->format('M j, Y') }}</small>
                    @elseif ($record->approved_at)
                        <small>Approved {{ $record->approved_at->format('M j, Y') }}</small>
                    @endif
                </div>

                <div class="maint-meta-item">
                    <span>Condition @if ($record->cost !== null) / Cost @endif</span>
                    <strong>{{ str($record->asset?->condition ?? '—')->headline() }}</strong>
                    @if ($record->cost !== null)
                        <small>{{ number_format((float) $record->cost, 2) }}</small>
                    @endif
                </div>
            </div>

            <div class="maint-problem-box">
                <div class="maint-problem-head">
                    <span>Problem description</span>
                    @if ($record->attachment_path)
                        <a class="ui-link maint-attach-link" href="{{ route('operations.attachments.download', ['type' => 'maintenance', 'id' => $record->id]) }}">
                            <x-icon name="download" /> Damage photo
                        </a>
                    @endif
                </div>
                <p>{{ $record->description }}</p>
            </div>

            @if ($hasRepairSummary)
                <div class="maint-notes-grid">
                    @if ($record->repair_description)
                        <div class="maint-note-tile">
                            <span>Repair performed</span>
                            <p>{{ $record->repair_description }}</p>
                        </div>
                    @endif
                    @if ($record->technical_notes)
                        <div class="maint-note-tile">
                            <span>Technical notes</span>
                            <p>{{ $record->technical_notes }}</p>
                        </div>
                    @endif
                    @if ($record->replaced_parts)
                        <div class="maint-note-tile">
                            <span>Replaced parts</span>
                            <p>{{ $record->replaced_parts }}</p>
                        </div>
                    @endif
                    @if ($record->received_at || $record->handover_remarks)
                        <div class="maint-note-tile">
                            <span>Receipt handover</span>
                            <p>
                                @if ($record->received_at)
                                    Confirmed by {{ $record->receivedBy?->name }} · {{ $record->received_at->format('M j, Y · H:i') }}
                                @endif
                                @if ($record->handover_remarks)
                                    @if ($record->received_at)<br>@endif
                                    {{ $record->handover_remarks }}
                                @endif
                            </p>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        @if ($isTech && in_array($record->status, ['requested', 'in_progress'], true))
            <section class="ui-card maint-form-card" aria-label="Update repair progress">
                <div class="maint-card-head">
                    <h2>Repair progress</h2>
                </div>
                <form method="POST" action="{{ route('operations.maintenance.update', $record) }}" class="maint-progress-form">
                    @csrf @method('PUT')
                    <div class="maint-form-row-4">
                        <x-form.field name="status" label="Progress" type="select" required :options="['in_progress' => 'In progress', 'awaiting_receipt' => 'Repair complete · return to Admin']" :value="$record->status" />
                        <x-form.field name="outcome" label="Repair outcome" type="select" :options="\App\Models\MaintenanceRecord::OUTCOMES" :value="$record->outcome" placeholder="Choose at completion" />
                        <x-form.field name="condition" label="Final condition" type="select" :options="['good' => 'Good', 'fair' => 'Fair', 'damaged' => 'Damaged']" :value="$record->final_condition" placeholder="Choose at completion" />
                        <x-form.field name="cost" label="Repair cost" type="number" min="0" step="0.01" placeholder="0.00" :value="$record->cost" />
                    </div>
                    <div class="maint-form-row-2">
                        <x-form.field name="repair_description" label="Repair performed" type="textarea" rows="3" maxlength="5000" placeholder="Describe the repair work done" :value="$record->repair_description" />
                        <x-form.field name="technical_notes" label="Technical notes / progress" type="textarea" rows="3" required minlength="3" maxlength="5000" placeholder="Add progress or diagnostic notes" :value="$record->technical_notes" />
                    </div>
                    <x-form.field name="replaced_parts" label="Replaced parts (optional)" placeholder="List any replaced components" maxlength="2000" :value="$record->replaced_parts" />
                    <div class="maint-form-actions">
                        <button class="ui-btn ui-btn-primary" type="submit">
                            <x-icon name="check" /> Save repair progress
                        </button>
                    </div>
                </form>
            </section>
        @endif

        @if ($canManage && in_array($record->status, ['approved', 'requested', 'in_progress', 'awaiting_receipt'], true))
            @php
                $hasHolder = $record->asset?->current_employee_id !== null;
                $statusChoices = $hasHolder
                    ? ['available' => 'Available (return to stock)', 'assigned' => 'Assigned (keep with current holder)']
                    : ['available' => 'Available (ready for assignment)'];
            @endphp
            <section class="ui-card maint-form-card" aria-label="Complete maintenance and restore asset status">
                <div class="maint-card-head">
                    <h2>Complete maintenance &amp; restore status</h2>
                </div>
                <form method="POST" action="{{ route('operations.maintenance.complete', $record) }}" class="maint-progress-form">
                    @csrf @method('PUT')
                    <div class="maint-form-row-3">
                        <x-form.field name="final_condition" label="Restored condition" type="select" required :options="['good' => 'Good (reusable)', 'fair' => 'Fair (reusable)', 'damaged' => 'Damaged (cannot be repaired)']" :value="$record->final_condition ?? 'good'" />
                        <x-form.field name="asset_status" label="Asset status" type="select" required :options="$statusChoices" :value="$hasHolder ? 'assigned' : 'available'" />
                        <x-form.field name="cost" label="Repair cost (optional)" type="number" min="0" step="0.01" placeholder="0.00" :value="$record->cost" />
                    </div>
                    <div class="maint-form-row-2">
                        <x-form.field name="repair_description" label="Repair notes (optional)" type="textarea" rows="2" placeholder="Describe work completed" maxlength="5000" :value="$record->repair_description" />
                        <x-form.field name="handover_remarks" label="Remarks (optional)" type="textarea" rows="2" placeholder="Optional remarks" maxlength="2000" :value="$record->handover_remarks" />
                    </div>
                    <div class="maint-form-actions">
                        <button class="ui-btn ui-btn-primary" type="submit" data-confirm="Complete maintenance and update this asset's status?">
                            <x-icon name="check" /> Complete &amp; update status
                        </button>
                    </div>
                </form>
            </section>
        @endif

        <div class="maint-section-head">
            <h2>Maintenance history</h2>
            <span class="maint-count-pill">{{ number_format($record->history->count()) }}</span>
        </div>

        <x-table caption="Maintenance history" class="maint-table">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>Action</th>
                    <th>Status change</th>
                    <th>Performed by</th>
                    <th>Remarks</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($record->history as $entry)
                    <tr>
                        <td class="maint-date">{{ $entry->occurred_at?->format('M j, Y · H:i') }}</td>
                        <td><strong>{{ str($entry->action)->replace('_', ' ')->headline() }}</strong></td>
                        <td>
                            {{ $entry->previous_status ? str($entry->previous_status)->replace('_', ' ')->headline().' → ' : '' }}{{ str($entry->new_status)->replace('_', ' ')->headline() }}
                        </td>
                        <td>{{ $entry->performedBy?->name ?? 'System' }}</td>
                        <td>{{ $entry->remarks ?: '—' }}</td>
                    </tr>
                @empty
                    <x-table.empty colspan="5" title="No history recorded." />
                @endforelse
            </tbody>
        </x-table>
    </div>

    <style>
        .maint-detail-page { gap: 14px; }
        .maint-detail-page .ui-page-header { margin-bottom: 0; }

        .maint-hero {
            display: grid;
            gap: 12px;
            padding: 16px 18px;
            border-radius: 14px;
        }
        .maint-hero-top {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            flex-wrap: wrap;
        }
        .maint-hero-badges {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .maint-type-pill {
            padding: 2px 9px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-size: 0.74rem;
            font-weight: 600;
        }
        .maint-hero-date {
            color: var(--color-muted);
            font-size: 0.8rem;
            font-variant-numeric: tabular-nums;
        }

        .maint-meta-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
        }
        .maint-meta-item {
            display: grid;
            gap: 2px;
            align-content: start;
            padding: 9px 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .maint-meta-item span {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .maint-meta-item strong {
            color: var(--color-ink);
            font-size: 0.88rem;
            font-weight: 650;
        }
        .maint-meta-item small {
            color: var(--color-muted);
            font-size: 0.74rem;
        }

        .maint-problem-box {
            display: grid;
            gap: 4px;
            padding: 10px 12px;
            border: 1px solid var(--color-border);
            border-left: 3px solid var(--color-warning);
            border-radius: 10px;
            background: var(--color-surface-muted);
        }
        .maint-problem-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }
        .maint-problem-head span {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .maint-attach-link {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 0.78rem;
            font-weight: 600;
        }
        .maint-attach-link .icon { width: 14px; height: 14px; }
        .maint-problem-box p {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.86rem;
            line-height: 1.45;
        }

        .maint-notes-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }
        .maint-note-tile {
            display: grid;
            gap: 3px;
            padding: 9px 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface);
        }
        .maint-note-tile span {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .maint-note-tile p {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.84rem;
            line-height: 1.45;
        }

        .maint-form-card {
            padding: 18px 20px;
            border-radius: 14px;
        }
        .maint-card-head {
            margin-bottom: 14px;
        }
        .maint-card-head h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.98rem;
            font-weight: 650;
            letter-spacing: -0.01em;
        }
        .maint-progress-form {
            display: grid;
            gap: 12px;
        }
        .maint-progress-form .ui-field { margin: 0; }
        .maint-form-row-4 {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 12px;
        }
        .maint-form-row-2 {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }
        .maint-form-actions {
            display: flex;
            justify-content: flex-end;
            padding-top: 10px;
            border-top: 1px solid var(--color-border);
        }

        .maint-section-head {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-top: 4px;
        }
        .maint-section-head h2 {
            margin: 0;
            color: var(--color-ink);
            font-size: 1rem;
            font-weight: 650;
            letter-spacing: -0.015em;
        }
        .maint-count-pill {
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
        .maint-table { border-radius: 14px; }
        .maint-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .maint-table .ui-table th,
        .maint-table .ui-table td { padding: 10px 12px; }
        .maint-date {
            font-variant-numeric: tabular-nums;
            color: var(--color-muted);
            white-space: nowrap;
        }

        @media (max-width: 960px) {
            .maint-meta-grid,
            .maint-form-row-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .maint-meta-grid,
            .maint-form-row-4,
            .maint-form-row-2,
            .maint-notes-grid { grid-template-columns: 1fr; }
        }
    </style>
</x-layouts.app>
