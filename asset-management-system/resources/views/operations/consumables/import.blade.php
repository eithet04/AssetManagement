<x-layouts.app title="Import consumable items">
    <div class="ui-page purchase-import-page">
        <x-page-header title="Import consumable items">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.import.template') }}">
                    <x-icon name="download" /> Excel template
                </a>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.index') }}">
                    <x-icon name="chevron-left" /> Back to inventory
                </a>
            </x-slot:actions>
        </x-page-header>

        <x-flash-messages />

        @if ($preview)
            @php
                $totalRows = count($preview['rows']);
                $errorCount = collect($preview['rows'])->filter(fn ($row) => count($row['errors']))->count();
                $readyCount = $totalRows - $errorCount;
            @endphp

            <section class="ui-stat-grid" aria-label="CSV validation summary">
                <x-stat-card label="Ready to import" :value="$readyCount" tone="success" icon="check-circle" />
                <x-stat-card label="Rows with errors" :value="$errorCount" :tone="$errorCount > 0 ? 'danger' : 'neutral'" icon="alert" />
            </section>

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="consumable-preview-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="verification" /></span>
                        <div><h2 id="consumable-preview-title">Review rows</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">{{ number_format($totalRows) }} {{ \Illuminate\Support\Str::plural('row', $totalRows) }}</span>
                </div>

                <div class="purchase-import-body">
                    <x-table caption="CSV preview">
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Item</th>
                                <th>Item type</th>
                                <th class="ui-col-num">Opening stock</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($preview['rows'] as $row)
                                <tr>
                                    <td>{{ $row['number'] }}</td>
                                    <td>{{ $row['data']['name'] ?? ($row['values'][0] ?? '—') }}</td>
                                    <td>{{ $row['values'][1] ?? '—' }}</td>
                                    <td class="ui-col-num">{{ $row['data']['opening_quantity'] ?? ($row['values'][6] ?? '—') }}</td>
                                    <td>
                                        @if ($row['errors'])
                                            <x-badge tone="danger">Error</x-badge>
                                            <ul class="purchase-import-errors">@foreach ($row['errors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                                        @else
                                            <x-badge tone="success">Ready</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="5" title="No consumable rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.import.index') }}">Choose another file</a>
                        @if (! $errorCount && ! $preview['fileErrors'] && $totalRows > 0)
                            <form method="POST" action="{{ route('operations.consumables.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ $totalRows }} {{ \Illuminate\Support\Str::plural('item', $totalRows) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <section class="ui-card purchase-import-card purchase-import-upload-card" aria-labelledby="consumable-upload-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <div><h2 id="consumable-upload-title">Upload Excel or CSV</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">.XLSX · .CSV</span>
                </div>

                <form class="purchase-import-form" method="POST" action="{{ route('operations.consumables.import.preview') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="purchase-import-dropzone @error('csv_file') has-error @enderror" for="consumable-csv" data-csv-dropzone>
                        <input
                            class="purchase-import-file-input"
                            id="consumable-csv"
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
                        <a class="ui-btn ui-btn-ghost" href="{{ route('operations.consumables.index') }}">Cancel</a>
                        <button class="ui-btn ui-btn-primary" type="submit">
                            Preview CSV <x-icon name="arrow-right" />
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
