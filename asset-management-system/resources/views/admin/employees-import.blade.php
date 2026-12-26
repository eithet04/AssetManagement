<x-layouts.app title="Import employees" section="Administration">
    <div class="ui-page purchase-import-page">
        <x-page-header title="Import employees">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import-template') }}">
                    <x-icon name="download" /> Excel template
                </a>
                <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users') }}">
                    <x-icon name="chevron-left" /> Back to employees
                </a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        @if ($preview)
            @php
                $totalRows = count($preview['rows']);
                $validCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['errors'] === []));
                $errorCount = $totalRows - $validCount;
                $duplicateCount = count(array_filter($preview['rows'], fn (array $row): bool => (bool) ($row['duplicate'] ?? false)));
            @endphp

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            @if ($errorCount > 0 && $validCount > 0)
                <x-alert tone="info">
                    Valid rows can be imported now. Highlighted error/duplicate rows will be skipped — you can download them as an Excel file, fix them, and re-upload.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="employee-preview-title">
                <x-import-preview-toolbar
                    :total="$totalRows"
                    :valid="$validCount"
                    :errors="$errorCount"
                    :duplicates="$duplicateCount"
                    titleId="employee-preview-title"
                />

                <div class="purchase-import-body">
                    <x-table caption="Employee import preview" class="import-preview-table">
                        <colgroup>
                            <col style="width: 5%">
                            <col style="width: 14%">
                            <col style="width: 20%">
                            <col style="width: 14%">
                            <col style="width: 14%">
                            <col style="width: 10%">
                            <col style="width: 23%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Employee</th>
                                <th>Email</th>
                                <th>Phone</th>
                                <th>Dept / Job title</th>
                                <th>Role</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($preview['rows'], 0, 1000) as $row)
                                @php
                                    $fields = $row['error_fields'] ?? [];
                                    $isErr = $row['errors'] !== [];
                                    $isDup = (bool) ($row['duplicate'] ?? false);
                                    $isInv = (bool) ($row['has_invalid'] ?? ($isErr && ! $isDup));
                                    $empCellErr = in_array('employee_code', $fields, true) || in_array('full_name', $fields, true);
                                    $orgCellErr = in_array('department', $fields, true) || in_array('job_title', $fields, true);
                                @endphp
                                <tr data-import-row="{{ $isErr ? 'error' : 'valid' }}">
                                    <td>{{ $row['number'] }}</td>
                                    <td @class(['import-cell-error' => $empCellErr])>
                                        <span class="ui-cell-main">{{ $row['values']['full_name'] ?: '—' }}</span>
                                        <span class="ui-cell-sub ui-code">{{ $row['values']['employee_code'] ?: '—' }}</span>
                                    </td>
                                    <td @class(['import-cell-error' => in_array('email', $fields, true)])>{{ $row['values']['email'] ?: '—' }}</td>
                                    <td @class(['import-cell-error' => in_array('phone', $fields, true)])>{{ $row['values']['phone'] ?: '—' }}</td>
                                    <td @class(['import-cell-error' => $orgCellErr])>
                                        <span class="ui-cell-main">{{ $row['values']['department'] ?: '—' }}</span>
                                        <span class="ui-cell-sub">{{ $row['values']['job_title'] ?: '—' }}</span>
                                    </td>
                                    <td @class(['import-cell-error' => in_array('role', $fields, true)])>{{ $row['values']['role'] ?: '—' }}</td>
                                    <td>
                                        @if ($isErr)
                                            <div class="import-status-badges">
                                                @if ($isDup)
                                                    <x-badge tone="warning">Duplicate</x-badge>
                                                @endif
                                                @if ($isInv)
                                                    <x-badge tone="danger">✕ Invalid</x-badge>
                                                @endif
                                            </div>
                                            <ul class="purchase-import-errors">@foreach ($row['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                                        @else
                                            <x-badge tone="success">✓ Valid</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="7" title="No employee rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    <p class="ui-muted" data-import-filter-empty hidden>No rows match the selected filter.</p>

                    @if ($totalRows > 1000)
                        <p class="ui-muted">Showing first 1,000 of {{ number_format($totalRows) }} rows (all rows are still validated and imported).</p>
                    @endif

                    <div class="purchase-import-actions">
                        <div class="import-action-group">
                            <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import.index') }}">Choose another file</a>
                            @if ($errorCount > 0 && $token)
                                <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import.errors', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download error rows (.xlsx)
                                </a>
                            @endif
                        </div>

                        @if ($validCount > 0 && $preview['fileErrors'] === [])
                            <form method="POST" action="{{ route('admin.users.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ number_format($validCount) }} valid {{ \Illuminate\Support\Str::plural('row', $validCount) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @else
                            <div class="import-disabled-wrap">
                                <span class="import-disabled-reason">No valid rows to import — fix the highlighted rows and upload again.</span>
                                <button class="ui-btn ui-btn-primary" type="button" disabled>
                                    Import 0 valid rows
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <x-import-dropzone
                :action="route('admin.users.import.preview')"
                :cancelUrl="route('admin.users')"
                fieldName="employee_file"
                inputId="employee-import-file"
                hint=".XLSX or .CSV · Auto-normalizes employee code (UPPERCASE) &amp; email (lowercase)"
            />
        @endif
    </div>
</x-layouts.app>
