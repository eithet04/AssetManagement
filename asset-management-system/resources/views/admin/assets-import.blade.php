<x-layouts.app title="Import assets" section="Assets">
    <div class="ui-page purchase-import-page">
        <x-page-header title="Import assets">
            <x-slot:actions>
                <a class="ui-btn ui-btn-secondary" href="{{ route('admin.assets.import-template') }}">
                    <x-icon name="download" /> Excel template
                </a>
                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.assets') }}">
                    <x-icon name="chevron-left" /> Back to asset register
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

            @if ($errorCount > 0)
                <x-alert tone="danger">
                    Asset import is all-or-nothing — fix all row errors below and upload the corrected file before importing.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="asset-preview-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="verification" /></span>
                        <div><h2 id="asset-preview-title">Review rows</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">{{ number_format($totalRows) }} {{ \Illuminate\Support\Str::plural('row', $totalRows) }}</span>
                </div>

                <div class="purchase-import-body">
                    <x-table caption="Asset import preview">
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Asset code</th>
                                <th>Asset</th>
                                <th>Item</th>
                                <th>Serial</th>
                                <th>Location</th>
                                <th>Purchase date</th>
                                <th>Condition / Status</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($preview['rows'], 0, 100) as $row)
                                <tr>
                                    <td>{{ $row['number'] }}</td>
                                    <td><span class="ui-code">{{ $row['data']['asset_code'] ?? '—' }}</span></td>
                                    <td>
                                        <span class="ui-cell-main">{{ $row['data']['name'] ?? '—' }}</span>
                                        @php($brandModel = collect([$row['data']['brand'] ?? null, $row['data']['model'] ?? null])->filter()->implode(' · '))
                                        @if ($brandModel !== '')
                                            <span class="ui-cell-sub">{{ $brandModel }}</span>
                                        @endif
                                    </td>
                                    <td>{{ $row['data']['category'] ?? '—' }}</td>
                                    <td>{{ $row['data']['serial_number'] ?? '—' }}</td>
                                    <td>{{ $row['data']['location'] ?? '—' }}</td>
                                    <td>{{ $row['data']['purchase_date'] ?? '—' }}</td>
                                    <td>{{ collect([$row['data']['condition'] ?? null, $row['data']['status'] ?? null])->filter()->map(fn ($v) => \Illuminate\Support\Str::headline($v))->implode(' · ') ?: '—' }}</td>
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
                                <x-table.empty colspan="9" title="No asset rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    @if ($totalRows > 100)
                        <p class="ui-muted">Showing first 100 of {{ number_format($totalRows) }} rows.</p>
                    @endif

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-secondary" href="{{ route('admin.assets.import.index') }}">Choose another file</a>
                        @if ($errorCount === 0 && $preview['fileErrors'] === [] && $totalRows > 0)
                            <form method="POST" action="{{ route('admin.assets.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ $totalRows }} {{ \Illuminate\Support\Str::plural('asset', $totalRows) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <section class="ui-card purchase-import-card purchase-import-upload-card" aria-labelledby="asset-upload-title">
                <div class="purchase-entry-heading">
                    <div class="purchase-entry-heading-main">
                        <span class="purchase-entry-section-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <div><h2 id="asset-upload-title">Upload Excel or CSV</h2></div>
                    </div>
                    <span class="purchase-entry-item-count">Max 10 MB · 5,000 rows</span>
                </div>

                <form class="purchase-import-form" method="POST" action="{{ route('admin.assets.import.preview') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="purchase-import-dropzone @error('csv_file') has-error @enderror" for="asset-import-file" data-asset-dropzone>
                        <input
                            class="purchase-import-file-input"
                            id="asset-import-file"
                            type="file"
                            name="csv_file"
                            accept=".xlsx,.csv,text/csv"
                            required
                            data-asset-input
                        >
                        <span class="purchase-import-dropzone-icon" aria-hidden="true"><x-icon name="upload" /></span>
                        <strong class="purchase-import-dropzone-title" data-asset-filename>Choose an Excel (.xlsx) or CSV file</strong>
                        <span class="purchase-import-dropzone-meta">.XLSX · .CSV · YYYY-MM-DD</span>
                    </label>
                    @error('csv_file')
                        <p class="ui-error">{{ $message }}</p>
                    @enderror

                    <div class="purchase-import-actions">
                        <a class="ui-btn ui-btn-ghost" href="{{ route('operations.assets') }}">Cancel</a>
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
        const dropzone = document.querySelector('[data-asset-dropzone]');
        const input = document.querySelector('[data-asset-input]');
        const label = document.querySelector('[data-asset-filename]');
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
