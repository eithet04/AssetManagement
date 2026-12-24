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
                $duplicateCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['duplicate']));
            @endphp

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            @if ($errorCount > 0 && $validCount > 0)
                <x-alert tone="info">
                    Valid rows can still be imported — rows with errors or duplicates will be skipped and listed after import.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="employee-preview-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="verification" /></span>
                        <div><h2 id="employee-preview-title">Review rows</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">{{ number_format($totalRows) }} {{ \Illuminate\Support\Str::plural('row', $totalRows) }}</span>
                </div>

                <div class="purchase-import-body">
                    <x-table caption="Employee import preview">
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Code</th>
                                <th>Full name</th>
                                <th>Email</th>
                                <th>Department</th>
                                <th>Job title</th>
                                <th>Role</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($preview['rows'], 0, 100) as $row)
                                <tr>
                                    <td>{{ $row['number'] }}</td>
                                    <td><span class="ui-code">{{ $row['values']['employee_code'] }}</span></td>
                                    <td>{{ $row['values']['full_name'] }}</td>
                                    <td>{{ $row['values']['email'] }}</td>
                                    <td>{{ $row['values']['department'] }}</td>
                                    <td>{{ $row['values']['job_title'] }}</td>
                                    <td>{{ $row['values']['role'] }}</td>
                                    <td>
                                        @if ($row['errors'])
                                            <x-badge :tone="$row['duplicate'] ? 'warning' : 'danger'">{{ $row['duplicate'] ? 'Duplicate / Error' : 'Error' }}</x-badge>
                                            <ul class="purchase-import-errors">@foreach ($row['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                                        @else
                                            <x-badge tone="success">Ready</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="8" title="No employee rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    @if ($totalRows > 100)
                        <p class="ui-muted">Showing first 100 of {{ number_format($totalRows) }} rows.</p>
                    @endif

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-secondary" href="{{ route('admin.users.import.index') }}">Choose another file</a>
                        @if ($validCount > 0 && $preview['fileErrors'] === [])
                            <form method="POST" action="{{ route('admin.users.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ $validCount }} valid {{ \Illuminate\Support\Str::plural('employee', $validCount) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <section class="ui-card purchase-import-card purchase-import-upload-card" aria-labelledby="employee-upload-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <div><h2 id="employee-upload-title">Upload Excel or CSV</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">Max 10 MB · 5,000 rows</span>
                </div>

                <form class="purchase-import-form" method="POST" action="{{ route('admin.users.import.preview') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="purchase-import-dropzone @error('employee_file') has-error @enderror" for="employee-import-file" data-employee-dropzone>
                        <input
                            class="purchase-import-file-input"
                            id="employee-import-file"
                            type="file"
                            name="employee_file"
                            accept=".xlsx,.csv,text/csv"
                            required
                            data-employee-input
                        >
                        <span class="purchase-import-dropzone-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <strong class="purchase-import-dropzone-title" data-employee-filename>Choose an Excel (.xlsx) or CSV file</strong>
                        <span class="purchase-import-dropzone-meta">.XLSX · .CSV · Auto-normalizes code &amp; email</span>
                    </label>
                    @error('employee_file')
                        <p class="ui-error">{{ $message }}</p>
                    @enderror

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-ghost" href="{{ route('admin.users') }}">Cancel</a>
                        <button class="ui-btn ui-btn-primary" type="submit">
                            Preview file <x-icon name="arrow-right" />
                        </button>
                    </div>
                </form>
            </section>
        @endif
    </div>

    <script>
    (() => {
        const dropzone = document.querySelector('[data-employee-dropzone]');
        const input = document.querySelector('[data-employee-input]');
        const label = document.querySelector('[data-employee-filename]');
        if (!dropzone || !input || !label) return;
        const updateName = () => {
            const file = input.files?.[0];
            label.textContent = file ? file.name : 'Choose an Excel (.xlsx) or CSV file';
            dropzone.classList.toggle('has-file', Boolean(file));
        };
        input.addEventListener('change', updateName);
    })();
    </script>
</x-layouts.app>
