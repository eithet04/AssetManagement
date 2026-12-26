<?php

namespace App\Http\Controllers;

use App\Actions\Consumables\ConsumableCsvImport;
use App\Actions\Consumables\LinkConsumablePurchase;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\ConsumableTransaction;
use App\Models\Location;
use App\Models\Supplier;
use App\Support\TextLimits;
use App\Support\XlsxTemplateBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ConsumableCsvImportController extends Controller
{
    private const DIRECTORY = 'consumable-csv-imports';

    public function index(Request $request, ConsumableCsvImport $importer): View
    {
        $token = $request->query('token');
        $preview = null;
        if (is_string($token) && Str::isUuid($token)) {
            $staged = $this->staged($request, $token);
            abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);
            $preview = $importer->parse(Storage::disk('local')->path($staged['path']));
        }

        return view('operations.consumables.import', compact('preview', 'token'));
    }

    public function template(): StreamedResponse
    {
        $items = Category::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $brands = Brand::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $locations = Location::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();
        $suppliers = Supplier::query()->where('is_active', true)->orderBy('name')->pluck('name')->all();

        $preferredItems = ['USB mouse', 'Office Equipment', 'Keyboard', 'HDMI cable', 'Printer ink cartridge', 'AA batteries'];
        $sampleItem = collect($preferredItems)->first(static fn (string $name): bool => in_array($name, $items, true))
            ?? ($items[0] ?? 'Office Equipment');
        $sampleBrand = $brands[0] ?? '';
        $sampleLocation = $locations[0] ?? '';
        $sampleSupplier = $suppliers[0] ?? 'Example Supplier';

        return XlsxTemplateBuilder::download(
            filename: 'consumable-import-template.xlsx',
            dataSheetName: 'Consumables',
            headers: ConsumableCsvImport::HEADERS,
            sampleRows: [
                ['USB mouse', $sampleItem, $sampleBrand, 'Wired USB mouse', 'piece', '5', '20', '8.50', $sampleLocation, $sampleSupplier, 'CONS-2026-001', today()->toDateString()],
            ],
            guideTitle: 'Consumable Import — Format Guide & Validation Rules',
            columnGuide: [
                ['column' => 'Item Name', 'required' => 'Required', 'format' => 'Unique consumable name within its Item Type, max 255 chars.', 'example' => 'USB mouse'],
                ['column' => 'Item Type', 'required' => 'Required', 'format' => 'Matched case-insensitively against active Items listed below.', 'example' => $sampleItem],
                ['column' => 'Brand', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Brands listed below, or leave blank.', 'example' => $sampleBrand ?: 'Logitech'],
                ['column' => 'Description', 'required' => 'Optional', 'format' => 'Optional description, max '.TextLimits::NOTE_MAX.' chars.', 'example' => 'Wired USB mouse'],
                ['column' => 'Unit', 'required' => 'Required', 'format' => 'Unit of measure (e.g. piece, box, pack, cartridge), max 40 chars.', 'example' => 'piece'],
                ['column' => 'Minimum Stock', 'required' => 'Required', 'format' => 'Whole number 0 to 100,000,000 (triggers low-stock alert).', 'example' => '5'],
                ['column' => 'Opening Quantity', 'required' => 'Required', 'format' => 'Whole number 0 to 100,000,000. If > 0, Unit Cost, Supplier & Received Date are required.', 'example' => '20'],
                ['column' => 'Unit Cost', 'required' => 'Conditional', 'format' => 'Required if Opening Quantity > 0. Number greater than 0 with up to 2 decimals.', 'example' => '8.50'],
                ['column' => 'Storage Location', 'required' => 'Optional', 'format' => 'Matched case-insensitively against active Locations listed below, or leave blank.', 'example' => $sampleLocation ?: 'Main Store'],
                ['column' => 'Supplier', 'required' => 'Conditional', 'format' => 'Required if Opening Quantity > 0. Matched case-insensitively against active Suppliers (inactive suppliers are rejected).', 'example' => $sampleSupplier],
                ['column' => 'Purchase Reference', 'required' => 'Optional', 'format' => 'Optional voucher / PO reference, max 255 chars.', 'example' => 'CONS-2026-001'],
                ['column' => 'Received Date', 'required' => 'Conditional', 'format' => 'Required if Opening Quantity > 0. Valid YYYY-MM-DD date (e.g. 2026-12-24); cannot be in the future.', 'example' => today()->toDateString()],
            ],
            referenceLists: [
                'Active Items (Item Type)' => $items,
                'Active Brands' => $brands,
                'Active Storage Locations' => $locations,
                'Active Suppliers' => $suppliers,
            ],
        );
    }

    public function preview(Request $request): RedirectResponse
    {
        $data = $request->validate(['csv_file' => ['required', 'file', 'mimes:csv,txt,xlsx', 'extensions:csv,xlsx', 'max:10240']]);
        $token = (string) Str::uuid();
        $extension = strtolower($data['csv_file']->getClientOriginalExtension() ?: 'csv');
        $path = Storage::disk('local')->putFileAs(self::DIRECTORY, $data['csv_file'], $token.'.'.$extension);
        abort_unless(is_string($path), 500, 'The file could not be stored for preview.');
        $request->session()->put('consumable_csv_imports.'.$token, ['path' => $path, 'user_id' => $request->user()->id]);

        return to_route('operations.consumables.import.index', ['token' => $token]);
    }

    public function confirm(Request $request, ConsumableCsvImport $importer): RedirectResponse
    {
        $data = $request->validate(['token' => ['required', 'uuid']]);
        $staged = $this->staged($request, $data['token']);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);
        $parsed = $importer->parse(Storage::disk('local')->path($staged['path']));
        $invalid = collect($parsed['rows'])->contains(fn (array $row) => $row['errors'] !== []);
        if ($parsed['fileErrors'] || $invalid) {
            return to_route('operations.consumables.import.index', ['token' => $data['token']])
                ->withErrors(['csv_file' => 'Nothing was imported. Correct the highlighted rows and upload the CSV again.']);
        }
        DB::transaction(function () use ($parsed, $request): void {
            foreach ($parsed['rows'] as $row) {
                $data = $row['data'];
                $item = ConsumableItem::query()->create([
                    'name' => $data['name'], 'category_id' => $data['category_id'], 'brand_id' => $data['brand_id'],
                    'description' => $data['description'], 'unit_of_measure' => $data['unit_of_measure'],
                    'minimum_stock' => $data['minimum_stock'], 'current_stock' => $data['opening_quantity'],
                    'unit_cost' => $data['unit_cost'], 'storage_location_id' => $data['storage_location_id'], 'is_active' => true,
                ]);
                if ((int) $data['opening_quantity'] > 0) {
                    $purchase = app(LinkConsumablePurchase::class)->handle($item, [
                        'quantity' => $data['opening_quantity'], 'unit_cost' => $data['unit_cost'],
                        'supplier' => $data['supplier'], 'reference' => $data['reference'], 'occurred_at' => $data['received_at'],
                    ], $request->user()->id);
                    ConsumableTransaction::query()->create([
                        'purchase_record_id' => $purchase->id, 'consumable_item_id' => $item->id, 'type' => 'in',
                        'quantity_change' => $data['opening_quantity'], 'previous_stock' => 0,
                        'new_stock' => $data['opening_quantity'], 'unit_cost' => $data['unit_cost'],
                        'supplier' => $data['supplier'], 'reference' => $data['reference'],
                        'storage_location_id' => $data['storage_location_id'],
                        'notes' => 'Opening stock imported from CSV row '.$row['number'].'.',
                        'occurred_at' => $data['received_at'], 'recorded_by_user_id' => $request->user()->id,
                    ]);
                }
            }
        });
        Storage::disk('local')->delete($staged['path']);
        $request->session()->forget('consumable_csv_imports.'.$data['token']);

        return to_route('operations.consumables.index')->with('status', count($parsed['rows']).' consumable items imported. Opening quantities were recorded as Stock In transactions.');
    }

    public function errorRows(Request $request, string $token, ConsumableCsvImport $importer): StreamedResponse
    {
        abort_unless(Str::isUuid($token), 404);
        $staged = $this->staged($request, $token);
        abort_unless($staged && Storage::disk('local')->exists($staged['path']), 404);

        $parsed = $importer->parse(Storage::disk('local')->path($staged['path']));
        $errorRows = array_values(array_filter($parsed['rows'], fn (array $row): bool => $row['errors'] !== []));
        abort_if($errorRows === [], 404);

        $rawRows = [];
        $details = [];
        foreach ($errorRows as $row) {
            $rawRows[] = $row['values'];
            $status = ($row['duplicate'] ?? false) && ($row['has_invalid'] ?? false)
                ? 'Duplicate & Invalid'
                : (($row['duplicate'] ?? false) ? 'Duplicate' : 'Invalid');
            $details[] = [
                'row' => $row['number'],
                'status' => $status,
                'errors' => implode(' | ', $row['errors']),
            ];
        }

        return XlsxTemplateBuilder::downloadErrorRows(
            filename: 'consumable-import-error-rows.xlsx',
            dataSheetName: 'Consumables',
            headers: ConsumableCsvImport::HEADERS,
            errorRows: $rawRows,
            errorDetails: $details,
        );
    }

    private function staged(Request $request, string $token): ?array
    {
        $staged = $request->session()->get('consumable_csv_imports.'.$token);

        return is_array($staged) && ($staged['user_id'] ?? null) === $request->user()->id ? $staged : null;
    }
}
