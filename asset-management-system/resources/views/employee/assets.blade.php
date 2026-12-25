@php
    $user = auth()->user();
    $isEmployee = $user->role?->slug === \App\Models\User::ROLE_EMPLOYEE;
    $reportableAssets = $assignedAssets->filter(fn ($asset) => $asset->maintenanceRecords->isEmpty());
@endphp

<x-layouts.app title="My assigned assets" section="My assigned assets">
    <div class="ui-page emp-assets-page">
        <x-page-header title="My assigned assets">
            @if ($isEmployee)
                <x-slot:actions>
                    <a class="ui-btn ui-btn-primary" href="{{ route('employee.requests') }}#new-request">
                        <x-icon name="plus" /> Request an asset
                    </a>
                </x-slot:actions>
            @endif
        </x-page-header>

        <x-flash-messages />

        <div class="emp-section-head">
            <h2>Assigned assets</h2>
            <span class="emp-count-pill">{{ number_format($assignedAssets->count()) }}</span>
        </div>

        <x-table caption="My assigned assets" class="emp-table emp-assets-table">
            <thead>
                <tr>
                    <th>Asset</th>
                    <th>Item</th>
                    <th>Brand / Model</th>
                    <th>Serial</th>
                    <th>Assigned</th>
                    <th>Location</th>
                    <th>Status</th>
                    <th class="emp-col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($assignedAssets as $asset)
                    <tr>
                        <td><x-asset-cell :asset="$asset" /></td>
                        <td><span class="asset-category-pill">{{ $asset->category?->name ?? '—' }}</span></td>
                        <td>{{ collect([$asset->brand, $asset->model])->filter()->implode(' · ') ?: '—' }}</td>
                        <td><span class="ui-code">{{ $asset->serial_number ?? '—' }}</span></td>
                        <td class="emp-date">{{ $asset->assignments->first()?->assigned_at?->format('M j, Y') ?? '—' }}</td>
                        <td>{{ $asset->location?->name ?? '—' }}</td>
                        <td>
                            <div class="emp-status-group">
                                <x-badge :status="$asset->display_status" />
                                <x-badge :status="$asset->condition" />
                                @if ($openRepair = $asset->maintenanceRecords->first())
                                    <x-badge tone="warning">{{ $openRepair->status === 'reported' ? 'Problem reported' : 'Under maintenance' }}</x-badge>
                                @endif
                            </div>
                        </td>
                        <td class="emp-col-actions">
                            <div class="emp-actions">
                                <a
                                    class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                    href="{{ route('assets.lifecycle', $asset) }}"
                                    aria-label="Lifecycle timeline"
                                >
                                    <x-icon name="clock" />
                                </a>
                                @if ($isEmployee && $asset->maintenanceRecords->isEmpty())
                                    <button
                                        class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-danger"
                                        type="button"
                                        data-dialog-open="report-problem"
                                        data-fill-asset_id="{{ $asset->id }}"
                                        aria-label="Report a problem"
                                    >
                                        <x-icon name="alert" />
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <x-table.empty colspan="8" title="No assets are currently assigned to your account.">
                        @if ($isEmployee)
                            <a class="ui-btn ui-btn-primary ui-btn-sm" href="{{ route('employee.requests') }}#new-request">
                                <x-icon name="plus" /> Request an asset
                            </a>
                        @endif
                    </x-table.empty>
                @endforelse
            </tbody>
        </x-table>
    </div>

    @if ($isEmployee)
        <x-dialog-form id="report-problem" class="asset-action-form" title="Report a problem" :action="route('employee.maintenance.report')" submit="Send report">
            <div class="asset-action-target ui-field-full">
                <span class="asset-action-target-icon is-warning" aria-hidden="true"><x-icon name="maintenance" /></span>
                <div class="asset-action-target-meta">
                    <span>Maintenance report</span>
                    <strong>{{ $user->name }}</strong>
                </div>
            </div>
            <x-form.field name="asset_id" label="Asset" type="select" data-searchable :options="$reportableAssets->mapWithKeys(fn ($asset) => [$asset->id => $asset->asset_code.' — '.$asset->name])->all()" placeholder="Select asset" :wide="true" required scope="report-problem" />
            <x-form.field name="issue_description" label="Issue description" type="textarea" rows="3" placeholder="Describe the damage or fault" required minlength="5" maxlength="5000" :wide="true" scope="report-problem" />
        </x-dialog-form>
    @endif

    <style>
        .emp-assets-page .ui-page-header { margin-bottom: 16px; }
        .emp-section-head {
            display: flex;
            align-items: center;
            gap: 10px;
            margin: 0 0 10px;
        }
        .emp-section-head h2 {
            margin: 0;
            font-size: 1.04rem;
            letter-spacing: -0.02em;
            color: var(--color-ink);
        }
        .emp-count-pill {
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
        .emp-table { border-radius: 14px; }
        .emp-table .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .emp-table .ui-table th,
        .emp-table .ui-table td { padding: 11px 12px; }
        .emp-date {
            font-variant-numeric: tabular-nums;
            color: var(--color-muted);
            white-space: nowrap;
        }
        .emp-col-actions { text-align: left !important; width: 92px; }
        .emp-actions {
            display: flex;
            align-items: center;
            justify-content: flex-start;
            gap: 6px;
        }
        .emp-status-group {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 5px;
        }
        @media (max-width: 760px) {
            .emp-assets-table .ui-table { min-width: 720px; }
        }
    </style>
</x-layouts.app>
