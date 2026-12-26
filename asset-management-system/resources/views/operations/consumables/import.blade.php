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
                $validCount = $totalRows - $errorCount;
                $duplicateCount = collect($preview['rows'])->filter(fn ($row) => (bool) ($row['duplicate'] ?? false))->count();
            @endphp

            @if ($preview['fileErrors'])
                <x-alert tone="danger">
                    <strong>File errors</strong>
                    <ul>@foreach ($preview['fileErrors'] as $error)<li>{{ $error }}</li>@endforeach</ul>
                </x-alert>
            @endif

            @if ($errorCount > 0)
                <x-alert tone="danger">
                    Consumable import is all-or-nothing — fix all {{ number_format($errorCount) }} error {{ \Illuminate\Support\Str::plural('row', $errorCount) }} below (or download the error rows Excel file, fix them, and re-upload) before importing.
                </x-alert>
            @endif

            <section class="ui-card purchase-import-card" aria-labelledby="consumable-preview-title">
                <x-import-preview-toolbar
                    :total="$totalRows"
                    :valid="$validCount"
                    :errors="$errorCount"
                    :duplicates="$duplicateCount"
                    titleId="consumable-preview-title"
                />

                <div class="purchase-import-body">
                    <x-table caption="Consumable import preview" class="import-preview-table">
                        <colgroup>
                            <col style="width: 5%">
                            <col style="width: 21%">
                            <col style="width: 11%">
                            <col style="width: 12%">
                            <col style="width: 11%">
                            <col style="width: 13%">
                            <col style="width: 27%">
                        </colgroup>
                        <thead>
                            <tr>
                                <th>Row</th>
                                <th>Item</th>
                                <th>Item type</th>
                                <th class="ui-col-num">Stock / Unit</th>
                                <th class="ui-col-num">Unit cost</th>
                                <th>Received</th>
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
                                    $stockUnitErr = in_array('opening_quantity', $fields, true) || in_array('minimum_stock', $fields, true) || in_array('unit_of_measure', $fields, true);
                                @endphp
                                <tr data-import-row="{{ $isErr ? 'error' : 'valid' }}">
                                    <td>{{ $row['number'] }}</td>
                                    <td @class(['import-cell-error' => in_array('name', $fields, true) || in_array('brand', $fields, true)])>
                                        <span class="ui-cell-main">{{ $row['data']['name'] ?? ($row['values'][0] ?? '—') }}</span>
                                        @if (! empty($row['values'][2]))
                                            <span class="ui-cell-sub">{{ $row['values'][2] }}</span>
                                        @endif
                                    </td>
                                    <td @class(['import-cell-error' => in_array('category', $fields, true)])>{{ $row['values'][1] ?? '—' }}</td>
                                    <td @class(['ui-col-num', 'import-cell-error' => $stockUnitErr])>
                                        <span class="ui-cell-main">{{ $row['data']['opening_quantity'] ?? ($row['values'][6] ?? '—') }}</span>
                                        <span class="ui-cell-sub">{{ $row['data']['unit_of_measure'] ?? ($row['values'][4] ?? '—') }}</span>
                                    </td>
                                    <td @class(['ui-col-num', 'import-cell-error' => in_array('unit_cost', $fields, true)])>{{ $row['data']['unit_cost'] ?? ($row['values'][7] ?: '—') }}</td>
                                    <td @class(['import-cell-error' => in_array('received_at', $fields, true) || in_array('supplier', $fields, true) || in_array('storage_location', $fields, true)])>{{ $row['data']['received_at'] ?? ($row['values'][11] ?: '—') }}</td>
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
                                <x-table.empty colspan="7" title="No consumable rows found." />
                            @endforelse
                        </tbody>
                    </x-table>

                    <p class="ui-muted" data-import-filter-empty hidden>No rows match the selected filter.</p>

                    @if ($totalRows > 1000)
                        <p class="ui-muted">Showing first 1,000 of {{ number_format($totalRows) }} rows (all rows are validated and imported).</p>
                    @endif

                    <div class="purchase-import-actions">
                        <div class="import-action-group">
                            <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.import.index') }}">Choose another file</a>
                            @if ($errorCount > 0 && $token)
                                <a class="ui-btn ui-btn-secondary" href="{{ route('operations.consumables.import.errors', ['token' => $token]) }}">
                                    <x-icon name="download" /> Download error rows (.xlsx)
                                </a>
                            @endif
                        </div>

                        @if (! $errorCount && ! $preview['fileErrors'] && $totalRows > 0)
                            <form method="POST" action="{{ route('operations.consumables.import.confirm') }}">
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
                :action="route('operations.consumables.import.preview')"
                :cancelUrl="route('operations.consumables.index')"
                fieldName="csv_file"
                inputId="consumable-csv"
                hint=".XLSX or .CSV · Dates in YYYY-MM-DD (e.g. 2026-12-24) · All-or-nothing import"
            />
        @endif
    </div>
</x-layouts.app>
