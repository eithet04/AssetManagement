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
                        <x-stat-card label="Invalid" :value="$result['failed']" :tone="$result['failed'] > 0 ? 'danger' : 'neutral'" icon="alert" />
                        <x-stat-card label="Duplicates skipped" :value="$result['duplicates']" :tone="$result['duplicates'] > 0 ? 'warning' : 'neutral'" icon="clock" />
                    </div>

                    <div class="purchase-import-actions">
                        <div class="import-action-group">
                            @if (! empty($result['error_xlsx_path']))
                                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import.errors', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download error rows (.xlsx)
                                </a>
                            @elseif (! empty($result['failed_path']))
                                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import.failed', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download failed rows
                                </a>
                            @endif
                        </div>
                        <a class="ui-btn ui-btn-primary" href="{{ route('operations.purchases') }}">
                            View purchases <x-icon name="arrow-right" />
                        </a>
                    </div>
                </div>
            </section>
        @elseif ($preview)
            @php
                $totalRows = count($preview['rows']);
                $validCount = count(array_filter($preview['rows'], fn (array $row): bool => $row['errors'] === [] && ! $row['duplicate']));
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
                    Valid rows can be imported now. Highlighted error/duplicate rows will be skipped — download them as an Excel file to fix and re-upload.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="preview-title">
                <x-import-preview-toolbar
                    :total="$totalRows"
                    :valid="$validCount"
                    :errors="$errorCount"
                    :duplicates="$duplicateCount"
                    titleId="preview-title"
                />

                <div class="purchase-import-body">
                    <x-table caption="Purchase import preview" class="import-preview-table">
                        <colgroup>
                            <col style="width: 5%">
                            <col style="width: 11%">
                            <col style="width: 20%">
                            <col style="width: 10%">
                            <col style="width: 14%">
                            <col style="width: 13%">
                            <col style="width: 27%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Received</th>
                                <th>Item / Brand</th>
                                <th>Item type</th>
                                <th>Supplier</th>
                                <th class="ui-col-num">Qty / Cost</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse (array_slice($preview['rows'], 0, 1000) as $row)
                                @php
                                    $fields = $row['error_fields'] ?? [];
                                    $isDup = (bool) ($row['duplicate'] ?? false);
                                    $isInv = $row['errors'] !== [];
                                    $isErr = $isDup || $isInv;
                                    $itemCellErr = in_array('item_name', $fields, true) || in_array('brand', $fields, true) || in_array('model', $fields, true);
                                    $qtyCostErr = in_array('quantity', $fields, true) || in_array('purchase_cost', $fields, true);
                                @endphp
                                <tr data-import-row="{{ $isErr ? 'error' : 'valid' }}">
                                    <td>{{ $row['number'] }}</td>
                                    <td @class(['import-cell-error' => in_array('received_at', $fields, true)])>{{ $row['data']['received_at'] ?? ($row['values'][8] ?? '—') }}</td>
                                    <td @class(['import-cell-error' => $itemCellErr])>
                                        <span class="ui-cell-main">{{ $row['data']['item_name'] ?? ($row['values'][0] ?? '—') }}</span>
                                        @php($bm = collect([$row['values'][2] ?? null, $row['values'][3] ?? null])->filter()->implode(' · '))
                                        @if ($bm !== '')
                                            <span class="ui-cell-sub">{{ $bm }}</span>
                                        @endif
                                    </td>
                                    <td @class(['import-cell-error' => in_array('category', $fields, true)])>{{ $row['values'][1] ?? '—' }}</td>
                                    <td @class(['import-cell-error' => in_array('supplier', $fields, true)])>{{ $row['data']['supplier'] ?? ($row['values'][6] ?? '—') }}</td>
                                    <td @class(['ui-col-num', 'import-cell-error' => $qtyCostErr])>
                                        <span class="ui-cell-main">{{ $row['data']['quantity'] ?? ($row['values'][4] ?? '—') }}</span>
                                        <span class="ui-cell-sub">{{ $row['data']['purchase_cost'] ?? ($row['values'][5] ?? '—') }}</span>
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
                                            <ul class="purchase-import-errors">
                                                @if ($isDup && ! empty($row['duplicate_reason']))
                                                    <li>{{ $row['duplicate_reason'] }}</li>
                                                @endif
                                                @foreach ($row['errors'] as $error)
                                                    <li>{{ $error }}</li>
                                                @endforeach
                                            </ul>
                                        @else
                                            <x-badge tone="success">✓ Valid</x-badge>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <x-table.empty colspan="7" title="No purchase rows were found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    <p class="ui-muted" data-import-filter-empty hidden>No rows match the selected filter.</p>

                    @if ($totalRows > 1000)
                        <p class="ui-muted">Showing first 1,000 of {{ number_format($totalRows) }} rows (all rows are validated and imported).</p>
                    @endif

                    <div class="purchase-import-actions">
                        <div class="import-action-group">
                            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import') }}">Choose another file</a>
                            @if ($errorCount > 0 && $token)
                                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.purchases.import.errors', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download error rows (.xlsx)
                                </a>
                            @endif
                        </div>

                        @if ($validCount > 0 && $preview['fileErrors'] === [])
                            <form method="POST" action="{{ route('operations.purchases.import.confirm') }}">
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
                :action="route('operations.purchases.import.preview')"
                :cancelUrl="route('operations.purchases')"
                fieldName="csv_file"
                inputId="purchase-csv-file"
                hint=".XLSX or .CSV · Dates in YYYY-MM-DD (e.g. 2026-12-24)"
            />
        @endif
    </div>
</x-layouts.app>
