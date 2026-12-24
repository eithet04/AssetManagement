@php
    $hasAuditFilters = collect($filters ?? [])->filter(fn ($value) => filled($value))->isNotEmpty();
@endphp

<x-layouts.app title="Audit Logs" section="Administration">
    <x-slot:head>
        <link rel="stylesheet" href="{{ asset('css/audit-logs.css') }}?v=5">
    </x-slot:head>
    <div class="ui-page audit-page">
        <x-page-header title="Audit Logs" />

        <section class="ui-stat-grid audit-summary" aria-label="Audit log summary">
            <x-stat-card label="Total activities" :value="number_format($totalActivities)" />
            <x-stat-card label="Successful" :value="number_format($successfulActivities)" tone="success" />
            <x-stat-card label="Failed" :value="number_format($failedActivities)" tone="danger" />
            <x-stat-card label="Login activities" :value="number_format($loginActivities)" tone="info" />
            <x-stat-card label="Changes today" :value="number_format($changesToday)" tone="warning" />
        </section>

        <form method="GET" action="{{ route('audit-logs') }}" class="ui-card audit-filter-card audit-filter-modern">
            <div class="audit-filter-top">
                <div class="audit-search-wrap">
                    <x-icon name="search" />
                    <input class="audit-search-input" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search by name, asset code, ID or description..." aria-label="Search audit logs">
                </div>
                <div class="audit-filter-top-actions">
                    @if ($hasAuditFilters)
                        <a class="ui-btn ui-btn-ghost" href="{{ route('audit-logs') }}">Reset</a>
                    @endif
                    <button class="ui-btn ui-btn-primary" type="submit">Apply filters</button>
                </div>
            </div>

            <div class="audit-filter-row">
                <label class="ui-field">
                    <span class="ui-label">User</span>
                    <select class="ui-control" name="user_id">
                        <option value="">All users</option>
                        @foreach ($users as $userOption)
                            <option value="{{ $userOption->actor_user_id }}" @selected((string) ($filters['user_id'] ?? '') === (string) $userOption->actor_user_id)>{{ $userOption->actor_name }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Role</span>
                    <select class="ui-control" name="role">
                        <option value="">All roles</option>
                        @foreach ($roles as $roleOption)
                            <option value="{{ $roleOption }}" @selected(($filters['role'] ?? '') === $roleOption)>{{ $roleOption }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Module</span>
                    <select class="ui-control" name="module">
                        <option value="">All modules</option>
                        @foreach ($modules as $moduleOption)
                            <option value="{{ $moduleOption }}" @selected(($filters['module'] ?? '') === $moduleOption)>{{ str($moduleOption)->headline() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Action</span>
                    <select class="ui-control" name="action">
                        <option value="">All actions</option>
                        @foreach ($actions as $actionOption)
                            <option value="{{ $actionOption }}" @selected(($filters['action'] ?? '') === $actionOption)>{{ str($actionOption)->headline() }}</option>
                        @endforeach
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Result</span>
                    <select class="ui-control" name="result">
                        <option value="">All results</option>
                        <option value="success" @selected(($filters['result'] ?? '') === 'success')>Success</option>
                        <option value="failed" @selected(($filters['result'] ?? '') === 'failed')>Failed</option>
                    </select>
                </label>
                <label class="ui-field">
                    <span class="ui-label">Date range</span>
                    <select class="ui-control" name="period">
                        <option value="">Any time</option>
                        @foreach (['today' => 'Today', 'week' => 'This week', 'month' => 'This month', 'year' => 'This year', 'custom' => 'Custom dates'] as $value => $label)
                            <option value="{{ $value }}" @selected(($filters['period'] ?? '') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </label>
            </div>

            <div class="audit-custom-dates-row">
                <label class="ui-field audit-custom-date">
                    <span class="ui-label">From</span>
                    <input class="ui-control" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}">
                </label>
                <label class="ui-field audit-custom-date">
                    <span class="ui-label">To</span>
                    <input class="ui-control" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}">
                </label>
            </div>
        </form>

        <x-table caption="Audit activity" class="audit-table-card audit-table-modern">
            <thead>
                <tr>
                    <th>Date</th>
                    <th>User</th>
                    <th>Module</th>
                    <th>Action</th>
                    <th>Description</th>
                    <th>Result</th>
                    <th class="audit-col-actions">Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="audit-date-cell">
                            <span class="ui-cell-main">{{ $log->created_at?->setTimezone(config('app.timezone'))->format('M j, Y') }}</span>
                        </td>
                        <td>
                            <div class="audit-user-head">
                                <span class="ui-cell-main">{{ $log->actor_name }}</span>
                                @if ($log->actor_role)
                                    <span class="audit-role-pill">{{ $log->actor_role }}</span>
                                @endif
                            </div>
                            <span class="ui-cell-sub">{{ $log->actor_email ?? 'Account unavailable' }}</span>
                        </td>
                        <td><span class="audit-module-pill">{{ str($log->module)->headline() }}</span></td>
                        <td><span class="audit-action-label">{{ str($log->action)->headline() }}</span></td>
                        <td class="audit-description">
                            {{ $log->description }}
                            @if ($log->subject_label)
                                <span class="ui-cell-sub">{{ $log->subject_label }}</span>
                            @endif
                        </td>
                        <td><x-badge :tone="$log->result === 'success' ? 'success' : 'danger'">{{ ucfirst($log->result) }}</x-badge></td>
                        <td class="audit-col-actions">
                            <button
                                class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn"
                                type="button"
                                onclick="document.getElementById('audit-log-details-{{ $log->id }}').showModal()"
                                aria-label="View details"
                            >
                                <x-icon name="eye" />
                            </button>

                            <dialog class="ui-dialog audit-modal" id="audit-log-details-{{ $log->id }}" aria-labelledby="audit-log-details-title-{{ $log->id }}">
                                <div class="ui-dialog-panel">
                                    <header class="ui-dialog-head">
                                        <h2 class="ui-dialog-title" id="audit-log-details-title-{{ $log->id }}">Activity details</h2>
                                        <form method="dialog">
                                            <button class="ui-btn ui-btn-ghost ui-btn-sm ui-icon-btn is-danger" type="submit" aria-label="Close">
                                                <x-icon name="close" />
                                            </button>
                                        </form>
                                    </header>
                                    <div class="ui-dialog-body audit-modal-body">
                                        <div class="audit-modal-banner">
                                            <div class="audit-modal-banner-text">
                                                <strong>{{ $log->description }}</strong>
                                                <span>{{ $log->actor_name }} · {{ $log->created_at?->setTimezone(config('app.timezone'))->format('M j, Y') }}</span>
                                            </div>
                                            <x-badge :tone="$log->result === 'success' ? 'success' : 'danger'">{{ ucfirst($log->result) }}</x-badge>
                                        </div>

                                        <dl class="audit-modal-grid">
                                            <div><dt>Record</dt><dd>{{ $log->subject_label ?? '—' }}</dd></div>
                                            <div><dt>Record ID</dt><dd class="ui-code">{{ $log->subject_id ?? '—' }}</dd></div>
                                            <div><dt>IP address</dt><dd class="ui-code">{{ $log->ip_address ?? '—' }}</dd></div>
                                            <div><dt>Route</dt><dd class="ui-code">{{ $log->route_name ?? '—' }}</dd></div>
                                        </dl>

                                        @if ($log->changes)
                                            <section class="audit-modal-section">
                                                <h3>Changes</h3>
                                                <div class="audit-modal-changes">
                                                    @foreach ($log->changes as $field => $change)
                                                        <div class="audit-modal-change-row">
                                                            <strong>{{ $field }}</strong>
                                                            <span>{{ $change['old'] ?? 'Not set' }}</span>
                                                            <span class="audit-arrow" aria-hidden="true">→</span>
                                                            <span class="is-new">{{ $change['new'] ?? 'Not set' }}</span>
                                                        </div>
                                                    @endforeach
                                                </div>
                                            </section>
                                        @endif

                                        @if ($log->details)
                                            <section class="audit-modal-section">
                                                <h3>Request summary</h3>
                                                <dl class="audit-modal-grid">
                                                    @foreach ($log->readableDetails() as $detailLabel => $detailValue)
                                                        <div><dt>{{ $detailLabel }}</dt><dd>{{ $detailValue }}</dd></div>
                                                    @endforeach
                                                </dl>
                                            </section>
                                        @endif

                                        @if ($log->user_agent)
                                            <div class="audit-modal-device">
                                                <span>Device</span>
                                                <strong>{{ $log->deviceDescription() }}</strong>
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            </dialog>
                        </td>
                    </tr>
                @empty
                    <x-table.empty colspan="7" title="No audit activity found." />
                @endforelse
            </tbody>
            <x-slot:footer>{{ $logs->links() }}</x-slot:footer>
        </x-table>
    </div>

    <style>
        .audit-summary .ui-stat.ui-tone-success .ui-stat-value { color: #047857; }
        .audit-summary .ui-stat.ui-tone-danger .ui-stat-value { color: #b91c1c; }
        .audit-summary .ui-stat.ui-tone-info .ui-stat-value { color: #1d4ed8; }
        .audit-summary .ui-stat.ui-tone-warning .ui-stat-value { color: #b45309; }
        .audit-filter-modern {
            display: grid;
            gap: 12px;
            padding: 14px 16px;
            border-radius: 14px;
            margin-bottom: 16px;
        }
        .audit-filter-top {
            display: flex;
            align-items: center;
            gap: 10px;
            flex-wrap: wrap;
        }
        .audit-search-wrap {
            flex: 1 1 280px;
            display: flex;
            align-items: center;
            gap: 9px;
            height: 38px;
            padding: 0 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface);
            color: var(--color-subtle);
            transition: border-color 140ms ease, box-shadow 140ms ease;
        }
        .audit-search-wrap:focus-within {
            border-color: var(--color-primary);
            box-shadow: 0 0 0 3px rgb(79 119 232 / 14%);
        }
        .audit-search-wrap .icon {
            width: 16px;
            height: 16px;
            flex: none;
        }
        .audit-search-input {
            width: 100%;
            border: 0;
            background: transparent;
            color: var(--color-ink);
            font: inherit;
            font-size: 0.88rem;
            outline: none;
        }
        .audit-filter-top-actions {
            display: flex;
            align-items: center;
            gap: 8px;
            flex: none;
        }
        .audit-filter-row {
            display: grid;
            grid-template-columns: repeat(6, minmax(0, 1fr));
            gap: 10px;
        }
        .audit-filter-row .ui-field {
            margin: 0;
            min-width: 0;
        }
        .audit-filter-row .ui-label {
            font-size: 0.72rem;
            color: var(--color-muted);
            margin-bottom: 4px;
        }
        .audit-filter-row .ui-control {
            height: 36px;
            font-size: 0.84rem;
        }
        .audit-custom-dates-row {
            display: none;
            grid-template-columns: repeat(2, minmax(0, 220px));
            gap: 10px;
        }
        .audit-filter-modern:has(select[name='period'] option:checked[value='custom']) .audit-custom-dates-row {
            display: grid;
        }
        .audit-filter-modern:has(select[name='period'] option:checked[value='custom']) .audit-custom-date {
            display: grid;
        }
        @media (max-width: 1120px) {
            .audit-filter-row { grid-template-columns: repeat(3, minmax(0, 1fr)); }
        }
        @media (max-width: 640px) {
            .audit-filter-row { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .audit-custom-dates-row { grid-template-columns: 1fr; }
        }
        .audit-table-modern { border-radius: 14px; }
        .audit-table-modern .ui-table {
            table-layout: fixed;
            width: 100%;
        }
        .audit-table-modern .ui-table th {
            background: var(--color-surface-muted);
            font-size: 0.7rem;
            letter-spacing: 0.055em;
        }
        .audit-table-modern .ui-table th,
        .audit-table-modern .ui-table td { padding: 11px 12px; }
        .audit-table-modern .ui-table th:nth-child(1) { width: 13%; }
        .audit-table-modern .ui-table th:nth-child(2) { width: 22%; }
        .audit-table-modern .ui-table th:nth-child(3) { width: 15%; }
        .audit-table-modern .ui-table th:nth-child(4) { width: 9%; }
        .audit-table-modern .ui-table th:nth-child(5) { width: 23%; }
        .audit-table-modern .ui-table th:nth-child(6) { width: 10%; }
        .audit-table-modern .ui-table th:nth-child(7) { width: 8%; }
        .audit-date-cell { font-variant-numeric: tabular-nums; }
        .audit-user-head {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .audit-role-pill,
        .audit-module-pill {
            display: inline-flex;
            align-items: center;
            padding: 2px 7px;
            border: 1px solid var(--color-border);
            border-radius: 999px;
            background: var(--color-surface-muted);
            color: var(--color-muted);
            font-size: 0.7rem;
            font-weight: 600;
        }
        .audit-module-pill {
            color: var(--color-ink);
            font-size: 0.74rem;
            padding: 2px 9px;
            white-space: nowrap;
        }
        .audit-action-label {
            font-size: 0.84rem;
            font-weight: 500;
            color: var(--color-ink);
        }
        .audit-col-actions { text-align: left !important; }

        /* Activity details modal */
        dialog.audit-modal {
            width: min(100% - 32px, 560px);
        }
        dialog.audit-modal .ui-dialog-head {
            align-items: center;
            padding: var(--space-4) var(--space-5);
        }
        .audit-modal-body {
            display: grid;
            gap: 14px;
            padding: var(--space-4) var(--space-5) var(--space-5);
        }
        .audit-modal-banner {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 12px;
            padding: 12px 14px;
            border: 1px solid color-mix(in srgb, var(--color-primary) 16%, var(--color-border));
            border-radius: var(--radius-md);
            background: linear-gradient(
                135deg,
                color-mix(in srgb, var(--color-primary-soft) 50%, var(--color-surface)) 0%,
                var(--color-surface-muted) 100%
            );
        }
        .audit-modal-banner-text {
            display: grid;
            gap: 3px;
            min-width: 0;
        }
        .audit-modal-banner-text strong {
            color: var(--color-ink);
            font-size: 0.9rem;
            font-weight: 650;
            line-height: 1.35;
        }
        .audit-modal-banner-text span {
            color: var(--color-muted);
            font-size: 0.78rem;
        }
        .audit-modal-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
            margin: 0;
        }
        .audit-modal-grid > div {
            display: grid;
            gap: 3px;
            padding: 10px 12px;
            border: 1px solid var(--color-border);
            border-radius: 10px;
            background: var(--color-surface-muted);
            min-width: 0;
        }
        .audit-modal-grid dt {
            color: var(--color-subtle);
            font-size: 0.68rem;
            font-weight: 700;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .audit-modal-grid dd {
            margin: 0;
            color: var(--color-ink);
            font-size: 0.84rem;
            font-weight: 550;
            overflow-wrap: anywhere;
        }
        .audit-modal-section {
            display: grid;
            gap: 8px;
        }
        .audit-modal-section h3 {
            margin: 0;
            color: var(--color-muted);
            font-size: 0.76rem;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }
        .audit-modal-changes {
            display: grid;
            gap: 6px;
        }
        .audit-modal-change-row {
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
            padding: 8px 11px;
            border: 1px solid var(--color-border);
            border-radius: 8px;
            background: var(--color-surface);
            font-size: 0.82rem;
        }
        .audit-modal-change-row strong { color: var(--color-ink); }
        .audit-modal-change-row .audit-arrow { color: var(--color-subtle); }
        .audit-modal-change-row .is-new { color: var(--color-primary-ink); font-weight: 600; }
        .audit-modal-device {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 9px 12px;
            border-top: 1px solid var(--color-border);
            font-size: 0.8rem;
        }
        .audit-modal-device span { color: var(--color-muted); font-weight: 600; }
        .audit-modal-device strong { color: var(--color-ink); font-weight: 500; }

        @media (max-width: 560px) {
            .audit-modal-grid { grid-template-columns: 1fr; }
        }
    </style>
</x-layouts.app>
