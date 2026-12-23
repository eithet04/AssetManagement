<x-layouts.app title="Import purchases" section="Purchasing">
    <div class="ui-page purchase-import-page">
        <x-page-header title="Import purchase records">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import.template') }}">
                    <x-icon name="download" /> Excel template
                </a>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases') }}">
                    <x-icon name="chevron-left" /> Back to purchases
                </a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        @if ($result)
            <section class="ui-card purchase-import-card" aria-labelledby="import-result-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-import-icon is-success" aria-hidden="true"><x-icon name="check-circle" /></span>
                        <div><h2 id="import-result-title">Import complete</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">{{ number_format($result['total']) }} {{ \Illuminate\Support\Str::plural('row', $result['total']) }}</span>
                </div>

                <div class="purchase-import-body">
                    <div class="ui-stat-grid" aria-label="Import results">
                        <x-stat-card label="Imported" :value="$result['imported']" tone="success" icon="check-circle" />
                        <x-stat-card label="Failed" :value="$result['failed']" :tone="$result['failed'] > 0 ? 'danger' : 'neutral'" icon="alert" />
                        <x-stat-card label="Duplicates skipped" :value="$result['duplicates']" :tone="$result['duplicates'] > 0 ? 'warning' : 'neutral'" icon="clock" />
                    </div>

                    <div class="purchase-import-actions">
                        @if ($result['failed_path'])
                            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import.failed', ['token' => $token]) }}">
                                <x-icon name="download" /> Download failed rows
                            </a>
                        @endif
                        <a class="ui-btn ui-btn-primary" href="{{ route('operations.purchases') }}">
                            View purchases <x-icon name="arrow-right" />
                        </a>
                    </div>
                </div>
            </section>
        @elseif ($preview)
            @php
                $validCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['errors'] === [] && ! $row['duplicate']));
                $failedCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['errors'] !== []));
                $duplicateCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['duplicate']));
            @endphp

            <section class="ui-stat-grid" aria-label="CSV validation summary">
                <x-stat-card label="Ready to import" :value="$validCount" tone="success" icon="check-circle" />
                <x-stat-card label="Rows with errors" :value="$failedCount" :tone="$failedCount > 0 ? 'danger' : 'neutral'" icon="alert" />
                <x-stat-card label="Duplicates" :value="$duplicateCount" :tone="$duplicateCount > 0 ? 'warning' : 'neutral'" icon="clock" />
            </section>

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="preview-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="verification" /></span>
                        <div><h2 id="preview-title">Review rows</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">{{ count($preview['rows']) }} {{ \Illuminate\Support\Str::plural('row', count($preview['rows'])) }}</span>
                </div>

                <div class="purchase-import-body">
                    <x-table caption="CSV preview">
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Received</th>
                                <th>Item name</th>
                                <th>Item</th>
                                <th>Brand / model</th>
                                <th>Supplier</th>
                                <th class="ui-col-num">Qty</th>
                                <th class="ui-col-num">Unit cost</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($preview['rows'], 0, 100) as $row)
                                <tr>
                                    <td>{{ $row['number'] }}</td>
                                    <td>{{ $row['data']['received_at'] ?? ($row['values'][8] ?? '—') }}</td>
                                    <td>{{ $row['data']['item_name'] ?? ($row['values'][0] ?? '—') }}</td>
                                    <td>{{ $row['values'][1] ?? '—' }}</td>
                                    <td>{{ collect([$row['values'][2] ?? null, $row['values'][3] ?? null])->filter()->implode(' · ') ?: '—' }}</td>
                                    <td>{{ $row['data']['supplier'] ?? ($row['values'][6] ?? '—') }}</td>
                                    <td class="ui-col-num">{{ $row['data']['quantity'] ?? ($row['values'][4] ?? '—') }}</td>
                                    <td class="ui-col-num">{{ $row['data']['purchase_cost'] ?? ($row['values'][5] ?? '—') }}</td>
                                    <td>
                                        @if ($row['duplicate'])
                                            <x-badge tone="warning">Duplicate</x-badge>
                                        @elseif ($row['errors'])
                                            <x-badge tone="danger">Error</x-badge>
                                            <ul class="purchase-import-errors">@foreach ($row['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                                        @else
                                            <x-badge tone="success">Ready</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="9" title="No purchase rows were found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    @if (count($preview['rows']) > 100)
                        <p class="ui-muted">Showing first 100 of {{ count($preview['rows']) }} rows.</p>
                    @endif

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import') }}">Choose another file</a>
                        @if ($validCount > 0 && $preview['fileErrors'] === [])
                            <form method="POST" action="{{ route('operations.purchases.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ $validCount }} valid {{ \Illuminate\Support\Str::plural('purchase', $validCount) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <section class="ui-card purchase-import-card purchase-import-upload-card" aria-labelledby="upload-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <div><h2 id="upload-title">Upload Excel or CSV</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">Max 10 MB · 5,000 rows</span>
                </div>

                <form class="purchase-import-form" method="POST" action="{{ route('operations.purchases.import.preview') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="purchase-import-dropzone @error('csv_file') has-error @enderror" for="purchase-csv-file" data-csv-dropzone>
                        <input
                            class="purchase-import-file-input"
                            id="purchase-csv-file"
                            type="file"
                            name="csv_file"
                            accept=".xlsx,.csv,text/csv"
                            required
                            data-csv-input
                        >
                        <span class="purchase-import-dropzone-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <strong class="purchase-import-dropzone-title" data-csv-filename>Choose an Excel (.xlsx) or CSV file</strong>
                        <span class="purchase-import-dropzone-meta">.XLSX · .CSV · YYYY-MM-DD</span>
                    </label>
                    @error('csv_file')
                        <p class="ui-error">{{ $message }}</p>
                    @enderror

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-ghost" href="{{ route('operations.purchases') }}">Cancel</a>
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
        const dropzone = document.querySelector('[data-csv-dropzone]');
        const input = document.querySelector('[data-csv-input]');
        const label = document.querySelector('[data-csv-filename]');
        if (!dropzone || !input || !label) return;

        const updateName = () => {
            const file = input.files?.[0];
            label.textContent = file ? file.name : 'Choose a CSV file or drag it here';
            dropzone.classList.toggle('has-file', Boolean(file));
        };

        input.addEventListener('change', updateName);
        ['dragenter', 'dragover'].forEach((type) => {
            dropzone.addEventListener(type, (event) => {
                event.preventDefault();
                dropzone.classList.add('is-dragging');
            });
        });
        ['dragleave', 'drop'].forEach((type) => {
            dropzone.addEventListener(type, (event) => {
                event.preventDefault();
                dropzone.classList.remove('is-dragging');
            });
        });
        dropzone.addEventListener('drop', (event) => {
            const files = event.dataTransfer?.files;
            if (!files?.length) return;
            input.files = files;
            updateName();
        });
    })();
    </script>
</x-layouts.app>
