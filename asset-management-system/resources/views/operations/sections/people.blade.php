<x-page-header :title="$pageTitle" />

<x-flash-messages />

<x-table caption="Employee asset register" class="people-assets-table">
    <thead>
        <tr>
            <th>Employee</th>
            <th>Status</th>
            <th>Job title</th>
            <th>Department</th>
            <th class="ui-col-num">Assets</th>
            <th>Assigned assets</th>
        </tr>
    </thead>
    <tbody>
        @forelse ($employees as $employee)
            @php
                $fullName = $formatName($employee);
                $initial = mb_strtoupper(mb_substr(trim($fullName ?: 'E'), 0, 1));
                $assetCount = $employee->assets->count();
            @endphp
            <tr>
                <td>
                    <div class="people-emp-cell">
                        <span class="people-avatar" aria-hidden="true">{{ $initial }}</span>
                        <div class="people-emp-meta">
                            <div class="people-emp-head">
                                <span class="ui-cell-main">{{ $fullName }}</span>
                                @if ($employee->employee_code)
                                    <span class="people-code-pill">{{ $employee->employee_code }}</span>
                                @endif
                            </div>
                            @if ($employee->email)
                                <span class="ui-cell-sub">{{ $employee->email }}</span>
                            @endif
                        </div>
                    </div>
                </td>
                <td>
                    <x-badge :tone="$employee->employment_status === 'active' ? 'success' : 'neutral'">
                        {{ ucfirst($employee->employment_status) }}
                    </x-badge>
                </td>
                <td>
                    @if ($employee->job_title_label)
                        <span class="ui-cell-main">{{ $employee->job_title_label }}</span>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
                <td>
                    <span class="ui-cell-main">{{ $employee->department?->name ?? '—' }}</span>
                </td>
                <td class="ui-col-num">
                    @if ($assetCount > 0)
                        <span class="people-count-pill">{{ number_format($assetCount) }}</span>
                    @else
                        <span class="people-zero">0</span>
                    @endif
                </td>
                <td>
                    @if ($assetCount > 0)
                        <div class="people-asset-list">
                            @foreach ($employee->assets as $asset)
                                <span class="people-asset-chip">
                                    <span class="people-asset-code">{{ $asset->asset_code }}</span>
                                    <span class="people-asset-name">{{ $asset->name }}</span>
                                </span>
                            @endforeach
                        </div>
                    @else
                        <span class="ui-muted">—</span>
                    @endif
                </td>
            </tr>
        @empty
            <x-table.empty colspan="6" title="No employee profiles found." />
        @endforelse
    </tbody>
    <x-slot:footer>{{ $employees->links() }}</x-slot:footer>
</x-table>

<style>
    .people-assets-table { border-radius: 14px; }
    .people-assets-table .ui-table th {
        background: var(--color-surface-muted);
        font-size: 0.7rem;
        letter-spacing: 0.055em;
    }
    .people-assets-table .ui-table th,
    .people-assets-table .ui-table td { padding: 12px 14px; }
    .people-emp-cell {
        display: flex;
        align-items: center;
        gap: 11px;
        min-width: 0;
    }
    .people-avatar {
        display: grid;
        place-items: center;
        width: 34px;
        height: 34px;
        flex: none;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.82rem;
        font-weight: 700;
    }
    .people-emp-meta {
        display: grid;
        gap: 2px;
        min-width: 0;
    }
    .people-emp-head {
        display: flex;
        align-items: center;
        gap: 7px;
        flex-wrap: wrap;
    }
    .people-code-pill {
        padding: 1px 7px;
        border: 1px solid var(--color-border);
        border-radius: 999px;
        background: var(--color-surface-muted);
        color: var(--color-muted);
        font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
        font-size: 0.7rem;
        font-weight: 600;
        white-space: nowrap;
    }
    .people-count-pill {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-width: 28px;
        padding: 2px 8px;
        border-radius: 999px;
        background: var(--color-primary-soft);
        color: var(--color-primary-ink);
        font-size: 0.78rem;
        font-weight: 700;
        font-variant-numeric: tabular-nums;
    }
    .people-zero {
        color: var(--color-subtle);
        font-variant-numeric: tabular-nums;
    }
    .people-asset-list {
        display: flex;
        flex-wrap: wrap;
        gap: 6px;
    }
    .people-asset-chip {
        display: inline-flex;
        align-items: center;
        gap: 6px;
        padding: 4px 9px;
        border: 1px solid var(--color-border);
        border-radius: 8px;
        background: var(--color-surface-muted);
        color: var(--color-ink);
        font-size: 0.78rem;
        line-height: 1.3;
    }
    .people-asset-code {
        font-family: ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace;
        font-size: 0.72rem;
        font-weight: 700;
        color: var(--color-primary-ink);
        white-space: nowrap;
    }
    .people-asset-name {
        font-weight: 500;
    }
</style>
