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
                $duplicateCount = count(array_filter($preview['rows'], fn (array $row): bool => (bool) ($row['duplicate'] ?? false)));
            @endphp

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            @if ($errorCount > 0)
                <x-alert tone="danger">
                    Asset import is all-or-nothing — fix all {{ number_format($errorCount) }} error {{ \Illuminate\Support\Str::plural('row', $errorCount) }} below (or download the error rows Excel file, fix them, and re-upload) before importing.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="asset-preview-title">
                <x-import-preview-toolbar
                    :total="$totalRows"
                    :valid="$validCount"
                    :errors="$errorCount"
                    :duplicates="$duplicateCount"
                    titleId="asset-preview-title"
                />

                <div class="purchase-import-body">
                    <x-table caption="Asset import preview" class="import-preview-table">
                        <colgroup>
                            <col style="width: 5%">
                            <col style="width: 21%">
                            <col style="width: 10%">
                            <col style="width: 11%">
                            <col style="width: 11%">
                            <col style="width: 16%">
                            <col style="width: 26%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Asset / Code</th>
                                <th>Item</th>
                                <th>Serial</th>
                                <th>Location</th>
                                <th>Date / Condition</th>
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
                                    $assetCellErr = in_array('asset_code', $fields, true) || in_array('name', $fields, true) || in_array('brand', $fields, true) || in_array('model', $fields, true);
                                    $dateCondErr = in_array('purchase_date', $fields, true) || in_array('condition', $fields, true) || in_array('status', $fields, true) || in_array('purchase_cost', $fields, true);
                                @endphp
                                <tr data-import-row="{{ $isErr ? 'error' : 'valid' }}">
                                    <td>{{ $row['number'] }}</td>
                                    <td @class(['import-cell-error' => $assetCellErr])>
                                        <span class="ui-cell-main">{{ $row['data']['name'] ?? '—' }}</span>
                                        <span class="ui-cell-sub ui-code">{{ $row['data']['asset_code'] ?? '—' }}</span>
                                        @php($brandModel = collect([$row['data']['brand'] ?? null, $row['data']['model'] ?? null])->filter()->implode(' · '))
                                        @if ($brandModel !== '')
                                            <span class="ui-cell-sub">{{ $brandModel }}</span>
                                        @endif
                                    </td>
                                    <td @class(['import-cell-error' => in_array('category', $fields, true)])>{{ $row['data']['category'] ?? '—' }}</td>
                                    <td @class(['import-cell-error' => in_array('serial_number', $fields, true)])>{{ $row['data']['serial_number'] ?? '—' }}</td>
                                    <td @class(['import-cell-error' => in_array('location', $fields, true)])>{{ $row['data']['location'] ?? '—' }}</td>
                                    <td @class(['import-cell-error' => $dateCondErr])>
                                        <span class="ui-cell-main">{{ $row['data']['purchase_date'] ?? '—' }}</span>
                                        <span class="ui-cell-sub">{{ collect([$row['data']['condition'] ?? null, $row['data']['status'] ?? null])->filter()->map(fn ($v) => \Illuminate\Support\Str::headline($v))->implode(' · ') ?: '—' }}</span>
                                    </td>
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
                                <x-table.empty colspan="7" title="No asset rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    <p class="ui-muted" data-import-filter-empty hidden>No rows match the selected filter.</p>

                    @if ($totalRows > 1000)
                        <p class="ui-muted">Showing first 1,000 of {{ number_format($totalRows) }} rows (all rows are validated and imported).</p>
                    @endif

                    <div class="purchase-import-actions">
                        <div class="import-action-group">
                            <a class="ui-btn ui-btn-secondary" href="{{ route('admin.assets.import.index') }}">Choose another file</a>
                            @if ($errorCount > 0 && $token)
                                <a class="ui-btn ui-btn-secondary" href="{{ route('admin.assets.import.errors', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download error rows (.xlsx)
                                </a>
                            @endif
                        </div>

                        @if ($errorCount === 0 && $preview['fileErrors'] === [] && $totalRows > 0)
                            <form method="POST" action="{{ route('admin.assets.import.confirm') }}">
                                @csrf
                                <input type="hidden" name="token" value="{{ $token }}">
                                <button class="ui-btn ui-btn-primary" type="submit">
                                    Import {{ number_format($totalRows) }} valid {{ \Illuminate\Support\Str::plural('row', $totalRows) }}
                                    <x-icon name="arrow-right" />
                                </button>
                            </form>
                        @else
                            <div class="import-disabled-wrap">
                                <span class="import-disabled-reason">
                                    All-or-nothing import is blocked because {{ number_format($errorCount) }} {{ \Illuminate\Support\Str::plural('row has', $errorCount) }} errors.
                                </span>
                                <button class="ui-btn ui-btn-primary" type="button" disabled title="Fix all error rows before importing">
                                    Import disabled
                                </button>
                            </div>
                        @endif
                    </div>
                </div>
            </section>
        @else
            <x-import-dropzone
                :action="route('admin.assets.import.preview')"
                :cancelUrl="route('operations.assets')"
                fieldName="csv_file"
                inputId="asset-import-file"
                hint=".XLSX or .CSV · Dates in YYYY-MM-DD (e.g. 2026-12-24) · All-or-nothing import"
            />
        @endif
    </div>
</x-layouts.app>
