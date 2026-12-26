<?php

namespace App\Http\Controllers;

use App\Actions\Purchases\PurchaseCsvImport;
use App\Models\Brand;
use App\Models\Category;
use App\Models\PurchaseMaster;
use App\Models\Supplier;
use App\Models\User;
use App\Notifications\AssetOperationNotification;
use App\Support\AuditLogger;
use App\Support\TextLimits;
use App\Support\XlsxTemplateBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PurchaseCsvImportController extends Controller
{
    private const STORAGE_DIRECTORY = 'purchase-csv-imports';

    public function index(Request $request, PurchaseCsvImport $importer): View
    {
        $token = $request->query('token');
        $preview = null;
        $result = null;

        if (is_string($token) && Str::isUuid($token)) {
            $result = $this->storedSessionValue($request, 'purchase_csv_results', $token);
            if (! $result) {
                $staged = $this->storedSessionValue($request, 'purchase_csv_imports', $token);
                abort_unless($staged, 404);
                abort_unless(Storage::disk('local')->exists($staged['path']), 404);
                $parsed = $importer->parse(Storage::disk('local')->path($staged['path']));
                $parsed['rows'] = $importer->markDuplicates($parsed['rows']);
                $preview = $parsed;
            }
        }

        return view('operations.purchase-import', compact('preview', 'result', 'token'));
    }

    public function template(): StreamedResponse
    {
        $items = Category::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $brands = Brand::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $suppliers = Supplier::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();

        $sampleItem = $items[0] ?? 'Laptop';
        $sampleBrand = $brands[0] ?? '';
        $sampleSupplier = $suppliers[0] ?? 'Example Supplier';

        return XlsxTemplateBuilder::download(
            filename: 'purchase-import-template.xlsx',
            dataSheetName: 'Purchases',
            headers: ['Item Name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description'],
            sampleRows: [
                ['Latitude 5440', $sampleItem, $sampleBrand, 'Latitude 5440', '2', '850.00', $sampleSupplier, 'PO-2026-001', now()->subMonth()->toDateString(), '14-inch business laptop'],
            ],
            guideTitle: 'Purchase Import — Format Guide & Validation Rules',
            columnGuide: [
                ['column' => 'Item Name', 'required' => 'Required', 'format' => 'Product or equipment name, max 255 chars. Cannot start with = or @.', 'example' => 'Latitude 5440'],
                ['column' => 'Item', 'required' => 'Required', 'format' => 'Matched case-insensitively against active Items listed below.', 'example' => $sampleItem],
                ['column' => 'Brand', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Brands listed below, or leave blank.', 'example' => $sampleBrand ?: 'Dell'],
                ['column' => 'Model', 'required' => 'Optional', 'format' => 'Model name/number, max 255 chars.', 'example' => 'Latitude 5440'],
                ['column' => 'Quantity', 'required' => 'Required', 'format' => 'Whole number greater than 0 (e.g. 1, 5, 10).', 'example' => '2'],
                ['column' => 'Unit Cost', 'required' => 'Required', 'format' => 'Number greater than 0 with up to 2 decimals (no currency symbol).', 'example' => '850.00'],
                ['column' => 'Supplier', 'required' => 'Required', 'format' => 'Matched case-insensitively against active Suppliers (new supplier names are created automatically; inactive suppliers are rejected).', 'example' => $sampleSupplier],
                ['column' => 'Purchase Order Reference', 'required' => 'Optional', 'format' => 'Voucher / PO number. Rows sharing Supplier + PO Reference + Received Date are grouped into one voucher.', 'example' => 'PO-2026-001'],
                ['column' => 'Received Date', 'required' => 'Required', 'format' => 'Valid date in YYYY-MM-DD format (e.g. 2026-12-24); cannot be in the future.', 'example' => now()->subMonth()->toDateString()],
                ['column' => 'Description', 'required' => 'Optional', 'format' => 'Additional purchase notes, max '.TextLimits::NOTE_MAX.' chars.', 'example' => '14-inch business laptop'],
            ],
            referenceLists: [
                'Active Items' => $items,
                'Active Brands' => $brands,
                'Active Suppliers' => $suppliers,
            ],
        );
    }

    public function preview(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240'],
        ]);
        $token = (string) Str::uuid();
        $extension = strtolower($validated['csv_file']->getClientOriginalExtension() ?: 'csv');
        $path = Storage::disk('local')->putFileAs(self::STORAGE_DIRECTORY, $validated['csv_file'], $token.'.'.$extension);

        abort_unless(is_string($path), 500, 'The uploaded file could not be staged.');
        $request->session()->put('purchase_csv_imports.'.$token, [
            'path' => $path,
            'user_id' => $request->user()->id,
        ]);

        return to_route('operations.purchases.import', ['token' => $token]);
    }

    public function confirm(Request $request, PurchaseCsvImport $importer): RedirectResponse
    {
        $validated = $request->validate(['token' => ['required', 'uuid']]);
        $token = $validated['token'];
        $staged = $this->storedSessionValue($request, 'purchase_csv_imports', $token);
        abort_unless($staged, 404);
        $disk = Storage::disk('local');
        abort_unless($disk->exists($staged['path']), 404);

        $parsed = $importer->parse($disk->path($staged['path']));
        $rows = $importer->markDuplicates($parsed['rows']);
        if ($parsed['fileErrors'] !== []) {
            return to_route('operations.purchases.import', ['token' => $token])
                ->withErrors(['csv_file' => implode(' ', $parsed['fileErrors'])]);
        }

        $validRows = array_values(array_filter($rows, fn (array $row): bool => $row['errors'] === [] && ! $row['duplicate']));
        $failedRows = array_values(array_filter($rows, fn (array $row): bool => $row['errors'] !== []));
        $duplicateRows = array_values(array_filter($rows, fn (array $row): bool => $row['duplicate']));
        $imported = 0;

        $groups = [];
        foreach ($validRows as $row) {
            $data = $row['data'];
            $groupKey = filled($data['purchase_order_reference'])
                ? mb_strtolower(trim($data['supplier'])).'|'.mb_strtolower(trim($data['purchase_order_reference'])).'|'.$data['received_at']
                : 'row:'.$row['number'];
            $groups[$groupKey][] = $row;
        }

        foreach ($groups as $group) {
            try {
                DB::transaction(function () use ($group, $request): void {
                    $common = $group[0]['data'];
                    $supplier = Supplier::resolveOrCreate($common['supplier']);
                    $master = PurchaseMaster::query()->create([
                        'supplier_id' => $supplier->id,
                        'supplier' => $supplier->name,
                        'purchase_order_reference' => $common['purchase_order_reference'],
                        'received_at' => $common['received_at'],
                        'recorded_by_user_id' => $request->user()->id,
                    ]);
                    foreach ($group as $row) {
                        $master->items()->create(collect($row['data'])->only([
                            'category_id', 'item_name', 'brand', 'brand_id', 'model', 'quantity', 'purchase_cost',
                            'description',
                        ])->all());
                    }
                });
                $imported += count($group);
            } catch (Throwable) {
                foreach ($group as $row) {
                    try {
                        DB::transaction(function () use ($row, $request): void {
                            $data = $row['data'];
                            $supplier = Supplier::resolveOrCreate($data['supplier']);
                            $master = PurchaseMaster::query()->create([
                                'supplier_id' => $supplier->id,
                                'supplier' => $supplier->name,
                                'purchase_order_reference' => $data['purchase_order_reference'],
                                'received_at' => $data['received_at'],
                                'recorded_by_user_id' => $request->user()->id,
                            ]);
                            $master->items()->create(collect($data)->only([
                                'category_id', 'item_name', 'brand', 'brand_id', 'model', 'quantity', 'purchase_cost',
                                'description',
                            ])->all());
                        });
                        $imported++;
                    } catch (Throwable) {
                        $row['errors'][] = 'The database could not save this purchase record. Check the row values and try again.';
                        $failedRows[] = $row;
                    }
                }
            }
        }

        $failedPath = null;
        $errorXlsxPath = null;
        if ($failedRows !== [] || $duplicateRows !== []) {
            $allErrorRows = [...$failedRows, ...$duplicateRows];
            $failedPath = self::STORAGE_DIRECTORY.'/'.$token.'-failed.csv';
            $disk->put($failedPath, $this->failedCsv($allErrorRows));

            $errorXlsxPath = self::STORAGE_DIRECTORY.'/'.$token.'-errors.xlsx';
            $disk->put($errorXlsxPath, $this->buildErrorWorkbookBinary($allErrorRows));
        }

        if ($imported > 0) {
            $recipients = User::query()->where('is_active', true)
                ->whereHas('role', fn ($query) => $query->whereIn('slug', [User::ROLE_ADMIN, User::ROLE_ASSET_CONTROLLER]))
                ->get();
            Notification::send($recipients, new AssetOperationNotification(
                'purchase_recorded',
                'Purchase records imported',
                "{$imported} purchase records were imported and are ready for asset registration.",
                route('operations.purchases'),
                ['imported_count' => $imported],
            ));
        }

        $summary = [
            'user_id' => $request->user()->id,
            'total' => count($rows),
            'imported' => $imported,
            'failed' => count($failedRows),
            'duplicates' => count($duplicateRows),
            'failed_path' => $failedPath,
            'error_xlsx_path' => $errorXlsxPath,
        ];
        app(AuditLogger::class)->record(
            actor: $request->user(),
            module: 'purchasing',
            action: 'imported',
            description: "{$request->user()->name} imported {$imported} purchase records from CSV; {$summary['failed']} failed and {$summary['duplicates']} were duplicates.",
            details: ['total_rows' => $summary['total'], 'imported' => $imported, 'failed' => $summary['failed'], 'duplicates' => $summary['duplicates']],
            request: $request,
        );
        $request->session()->put('purchase_csv_results.'.$token, $summary);
        $request->session()->forget('purchase_csv_imports.'.$token);
        $disk->delete($staged['path']);

        return to_route('operations.purchases.import', ['token' => $token]);
    }

    public function errorRows(Request $request, string $token, PurchaseCsvImport $importer): StreamedResponse
    {
        abort_unless(Str::isUuid($token), 404);

        $result = $this->storedSessionValue($request, 'purchase_csv_results', $token);
        if ($result && ! empty($result['error_xlsx_path']) && Storage::disk('local')->exists($result['error_xlsx_path'])) {
            return Storage::disk('local')->download($result['error_xlsx_path'], 'purchase-import-error-rows.xlsx');
        }

        $staged = $this->storedSessionValue($request, 'purchase_csv_imports', $token);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);

        $parsed = $importer->parse(Storage::disk('local')->path($staged['path']));
        $rows = $importer->markDuplicates($parsed['rows']);
        $errorRows = array_values(array_filter($rows, fn (array $row): bool => $row['errors'] !== [] || $row['duplicate']));
        abort_if($errorRows === [], 404);

        $binary = $this->buildErrorWorkbookBinary($errorRows);

        return response()->streamDownload(
            static function () use ($binary): void {
                echo $binary;
            },
            'purchase-import-error-rows.xlsx',
            [
                'Content-Type' => XlsxTemplateBuilder::MIME_TYPE,
                'Content-Length' => (string) strlen($binary),
            ],
        );
    }

    public function failedRows(Request $request, string $token): StreamedResponse
    {
        abort_unless(Str::isUuid($token), 404);
        $result = $this->storedSessionValue($request, 'purchase_csv_results', $token);
        abort_unless($result && $result['failed_path'] && Storage::disk('local')->exists($result['failed_path']), 404);

        return Storage::disk('local')->download($result['failed_path'], 'purchase-import-failed-rows.csv');
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function buildErrorWorkbookBinary(array $rows): string
    {
        $rawRows = [];
        $details = [];
        foreach ($rows as $row) {
            if ($row['errors'] === [] && ! $row['duplicate']) {
                continue;
            }
            $rawRows[] = array_pad(array_slice($row['values'], 0, count(PurchaseCsvImport::HEADERS)), count(PurchaseCsvImport::HEADERS), '');
            $messages = $row['errors'];
            if ($row['duplicate']) {
                $messages[] = $row['duplicate_reason'] ?? 'Duplicate purchase record.';
            }
            $status = $row['duplicate'] && ($row['has_invalid'] ?? false)
                ? 'Duplicate & Invalid'
                : ($row['duplicate'] ? 'Duplicate' : 'Invalid');
            $details[] = [
                'row' => $row['number'],
                'status' => $status,
                'errors' => implode(' | ', $messages),
            ];
        }

        return XlsxTemplateBuilder::buildErrorRowsBinary('Purchases', PurchaseCsvImport::HEADERS, $rawRows, $details);
    }

    /**
     * @param  list<array{number: int, values: list<string>, data: array<string, mixed>, errors: list<string>, duplicate: bool}>  $rows
     */
    private function failedCsv(array $rows): string
    {
        $stream = fopen('php://temp', 'w+b');
        fputcsv($stream, ['Item Name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description', 'Import Error'], ',', '"', '');
        foreach ($rows as $row) {
            if ($row['errors'] === [] && ! $row['duplicate']) {
                continue;
            }
            $values = array_map(fn (string $value): string => preg_match('/^[=+\-@\t\r]/', $value) ? "'".$value : $value, $row['values']);
            $values = array_pad(array_slice($values, 0, 10), 10, '');
            $message = $row['duplicate'] ? 'Duplicate purchase record; skipped.' : implode(' ', $row['errors']);
            fputcsv($stream, [...$values, 'CSV row '.$row['number'].': '.$message], ',', '"', '');
        }
        rewind($stream);
        $contents = stream_get_contents($stream);
        fclose($stream);

        return $contents === false ? '' : $contents;
    }

    /** @return array<string, mixed>|null */
    private function storedSessionValue(Request $request, string $collection, string $token): ?array
    {
        $value = $request->session()->get($collection.'.'.$token);

        return is_array($value) && (int) ($value['user_id'] ?? 0) === (int) $request->user()->id ? $value : null;
    }
}
