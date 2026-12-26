<?php

namespace Tests\Feature;

use App\Actions\Consumables\ConsumableCsvImport;
use App\Actions\Purchases\PurchaseCsvImport;
use App\Models\Asset;
use App\Models\Brand;
use App\Models\CatalogItem;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\JobTitle;
use App\Models\Location;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Support\EmployeeSpreadsheetReader;
use App\Support\SpreadsheetReader;
use App\Support\XlsxTemplateBuilder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class ExcelImportAndTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private function createAdmin(): User
    {
        $this->seed(RoleSeeder::class);
        $adminRole = Role::query()->where('slug', User::ROLE_ADMIN)->sole();

        return User::factory()->create(['role_id' => $adminRole->id, 'is_active' => true]);
    }

    /** @return array{sheet1: string, sheet2: string} */
    private function extractSheetsFromBinary(string $binary): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'test_xlsx_');
        file_put_contents($tmp, $binary);

        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmp) === true, 'Downloaded template must be a valid .xlsx zip archive.');

        $sheet1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        @unlink($tmp);

        $this->assertStringContainsString('name="Instructions"', $workbook);
        $this->assertNotEmpty($sheet1);
        $this->assertNotEmpty($sheet2);

        return ['sheet1' => $sheet1, 'sheet2' => $sheet2];
    }

    public function test_all_four_excel_templates_download_with_valid_headers_and_instructions_sheet(): void
    {
        $admin = $this->createAdmin();
        Department::query()->create(['code' => 'ENG', 'name' => 'Engineering']);
        JobTitle::query()->create(['name' => 'Senior Engineer', 'normalized_name' => 'senior engineer']);
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Brand::query()->create(['name' => 'Lenovo', 'normalized_name' => 'lenovo']);
        Location::query()->create(['name' => 'Yangon HQ']);
        Supplier::query()->create(['name' => 'Apex Tech', 'normalized_name' => 'apex tech']);

        // 1. Employee template
        $empRes = $this->actingAs($admin)->get(route('admin.users.import-template'));
        $empRes->assertOk();
        $empSheets = $this->extractSheetsFromBinary($empRes->streamedContent());
        $this->assertStringContainsString('employee_code', $empSheets['sheet1']);
        $this->assertStringContainsString('full_name', $empSheets['sheet1']);
        $this->assertStringNotContainsString('first_name', $empSheets['sheet1']);
        $this->assertStringContainsString('Engineering', $empSheets['sheet2']);
        $this->assertStringContainsString('Senior Engineer', $empSheets['sheet2']);
        $this->assertStringContainsString('Employee Import', $empSheets['sheet2']);

        // 2. Asset template
        $assetRes = $this->actingAs($admin)->get(route('admin.assets.import-template'));
        $assetRes->assertOk();
        $assetSheets = $this->extractSheetsFromBinary($assetRes->streamedContent());
        $this->assertStringContainsString('Asset code', $assetSheets['sheet1']);
        $this->assertStringContainsString('Laptop', $assetSheets['sheet2']);
        $this->assertStringContainsString('Yangon HQ', $assetSheets['sheet2']);
        $this->assertStringContainsString('Lenovo', $assetSheets['sheet2']);

        // 3. Purchase template
        $purRes = $this->actingAs($admin)->get(route('operations.purchases.import.template'));
        $purRes->assertOk();
        $purSheets = $this->extractSheetsFromBinary($purRes->streamedContent());
        $this->assertStringContainsString('Purchase Order Reference', $purSheets['sheet1']);
        $this->assertStringContainsString('Apex Tech', $purSheets['sheet2']);
        $this->assertStringContainsString('Laptop', $purSheets['sheet2']);

        // 4. Consumable template
        $consRes = $this->actingAs($admin)->get(route('operations.consumables.import.template'));
        $consRes->assertOk();
        $consSheets = $this->extractSheetsFromBinary($consRes->streamedContent());
        $this->assertStringContainsString('Opening Quantity', $consSheets['sheet1']);
        $this->assertStringContainsString('Yangon HQ', $consSheets['sheet2']);
        $this->assertStringContainsString('Apex Tech', $consSheets['sheet2']);
    }

    public function test_assets_purchases_and_consumables_can_be_imported_directly_from_xlsx_templates(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment']);
        Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell']);
        Location::query()->create(['name' => 'Main Store']);
        Supplier::query()->create(['name' => 'Global Supply', 'normalized_name' => 'global supply']);

        // 1. Round-trip Asset .xlsx template -> import directly!
        $assetBinary = $this->actingAs($admin)->get(route('admin.assets.import-template'))->streamedContent();
        $assetFile = UploadedFile::fake()->createWithContent('assets.xlsx', $assetBinary);

        $this->actingAs($admin)
            ->post(route('admin.assets.import'), ['csv_file' => $assetFile])
            ->assertRedirect(route('operations.assets'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('assets', ['asset_code' => 'AST-9001']);
        $this->assertSame(1, Asset::query()->count());

        // 2. Round-trip Purchase .xlsx template -> preview + confirm!
        $purchaseBinary = $this->actingAs($admin)->get(route('operations.purchases.import.template'))->streamedContent();
        $purchaseFile = UploadedFile::fake()->createWithContent('purchases.xlsx', $purchaseBinary);

        $previewRes = $this->actingAs($admin)
            ->post(route('operations.purchases.import.preview'), ['csv_file' => $purchaseFile]);
        $previewRes->assertRedirect();
        parse_str((string) parse_url($previewRes->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->assertNotEmpty($query['token'] ?? null);

        $this->actingAs($admin)
            ->post(route('operations.purchases.import.confirm'), ['token' => $query['token']])
            ->assertRedirect();
        $this->assertSame(1, PurchaseMaster::query()->count());

        // 3. Round-trip Consumable .xlsx template -> preview + confirm!
        $consumableBinary = $this->actingAs($admin)->get(route('operations.consumables.import.template'))->streamedContent();
        $consumableFile = UploadedFile::fake()->createWithContent('consumables.xlsx', $consumableBinary);

        $consPreview = $this->actingAs($admin)
            ->post(route('operations.consumables.import.preview'), ['csv_file' => $consumableFile]);
        $consPreview->assertRedirect();
        parse_str((string) parse_url($consPreview->headers->get('Location'), PHP_URL_QUERY), $consQuery);
        $this->assertNotEmpty($consQuery['token'] ?? null);

        $this->actingAs($admin)
            ->post(route('operations.consumables.import.confirm'), ['token' => $consQuery['token']])
            ->assertRedirect(route('operations.consumables.index'));
        $this->assertSame(1, ConsumableItem::query()->count());
    }

    public function test_excel_reader_normalizes_stripped_phone_zero_rejects_unknown_headers_and_decodes_excel_dates(): void
    {
        $reader = new EmployeeSpreadsheetReader(new SpreadsheetReader);

        // Excel serial date conversion (2026-12-23 -> serial 46379)
        $this->assertSame('2026-12-23', SpreadsheetReader::excelSerialToDate(46379));

        // Leading zero stripped by Excel on phone number (9785671086 -> 09785671086)
        $validBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'phone'],
            sampleRows: [['EMP-100', 'Su Hlaing', 'su.hlaing@gmail.com', '9785671086']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $validFile = UploadedFile::fake()->createWithContent('employees.xlsx', $validBinary);
        $parsed = $reader->rows($validFile);

        $this->assertCount(1, $parsed);
        $this->assertSame(2, $parsed[0]['_row_number']);
        $this->assertSame('Su Hlaing', $parsed[0]['full_name']);
        $this->assertSame('09785671086', $parsed[0]['phone']);

        // Unknown column header is strictly rejected
        $badHeaderBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'wrong_column'],
            sampleRows: [['EMP-101', 'Aung Kyaw', 'aung@gmail.com', 'oops']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $badFile = UploadedFile::fake()->createWithContent('bad-employees.xlsx', $badHeaderBinary);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unknown columns: wrong_column');
        $reader->rows($badFile);
    }

    public function test_all_four_imports_auto_normalize_casing_and_match_master_data_case_insensitively(): void
    {
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'tls', 'mail.mailers.smtp.port' => 587]);

        $admin = $this->createAdmin();
        $department = Department::query()->create(['code' => 'ENG', 'name' => 'Engineering']);
        $jobTitle = JobTitle::query()->create(['name' => 'Senior Engineer', 'normalized_name' => 'senior engineer']);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        $officeCategory = Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment']);
        $brand = Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell']);
        $location = Location::query()->create(['name' => 'Main Store']);
        Supplier::query()->create(['name' => 'Global Supply', 'normalized_name' => 'global supply']);

        // 1. Employee import: mixed-case headers, lowercase padded employee_code, mixed-case padded email,
        // and case-insensitive department/job_title/role all normalize and import cleanly.
        $mixedEmp = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['Employee_Code', 'Full_Name', 'Email', 'phone', 'Department', 'Job_Title', 'Role'],
            sampleRows: [['  emp-0001  ', '  Aye Chan  ', '  Aye@Gmail.Com  ', '09785671086', 'engineering', 'senior engineer', 'EMPLOYEE']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $empResponse = $this->actingAs($admin)
            ->post(route('admin.users.import'), [
                'employee_file' => UploadedFile::fake()->createWithContent('emp-mixed.xlsx', $mixedEmp),
            ]);
        $empResponse->assertRedirect(route('admin.users'));
        $this->assertSame([], (array) $empResponse->getSession()->get('import_failures', []));
        $this->assertDatabaseHas('users', [
            'email' => 'aye@gmail.com',
            'name' => 'Aye Chan',
        ]);
        $this->assertDatabaseHas('employees', [
            'employee_code' => 'EMP-0001',
            'email' => 'aye@gmail.com',
            'department_id' => $department->id,
            'job_title_id' => $jobTitle->id,
            'job_title' => 'Senior Engineer',
        ]);

        // 2. Asset import: mixed-case headers and values match case-insensitively and save canonical master data.
        $mixedAsset = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['asset', 'asset code', 'item', 'serial number', 'location', 'purchase date', 'purchase cost', 'condition', 'status', 'brand', 'model'],
            sampleRows: [['Dell XPS', 'AST-2002', 'laptop', 'SN-2002', 'main store', '2026-01-10', '900.00', 'under maintenance', 'available', 'dell', 'XPS']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $this->actingAs($admin)
            ->post(route('admin.assets.import'), [
                'csv_file' => UploadedFile::fake()->createWithContent('asset-mixed.xlsx', $mixedAsset),
            ])
            ->assertRedirect(route('operations.assets'))
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('assets', [
            'asset_code' => 'AST-2002',
            'category_id' => $category->id,
            'location_id' => $location->id,
            'condition' => 'under_maintenance',
            'status' => 'available',
        ]);

        // 3. Purchase import: mixed-case headers and master values match and resolve to canonical DB names.
        $purchaseImporter = app(PurchaseCsvImport::class);
        $tmpPur = tempnam(sys_get_temp_dir(), 'pur_m_').'.xlsx';
        file_put_contents($tmpPur, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Purchases',
            headers: ['item name', 'item', 'brand', 'model', 'quantity', 'unit cost', 'supplier', 'purchase order reference', 'received date', 'description'],
            sampleRows: [['Latitude', 'laptop', 'dell', '5440', '1', '850.00', 'global supply', 'PO-1', '2026-01-10', '']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $purParsed = $purchaseImporter->parse($tmpPur);
        @unlink($tmpPur);
        $this->assertSame([], $purParsed['fileErrors']);
        $this->assertSame([], $purParsed['rows'][0]['errors'] ?? []);
        $this->assertSame($category->id, $purParsed['rows'][0]['data']['category_id']);
        $this->assertSame($brand->id, $purParsed['rows'][0]['data']['brand_id']);
        $this->assertSame('Dell', $purParsed['rows'][0]['data']['brand']);
        $this->assertSame('Global Supply', $purParsed['rows'][0]['data']['supplier']);

        // 4. Consumable import: mixed-case headers and master values match and resolve to canonical DB names.
        $consumableImporter = app(ConsumableCsvImport::class);
        $tmpCons = tempnam(sys_get_temp_dir(), 'con_m_').'.xlsx';
        file_put_contents($tmpCons, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Consumables',
            headers: ['item name', 'item type', 'brand', 'description', 'unit', 'minimum stock', 'opening quantity', 'unit cost', 'storage location', 'supplier', 'purchase reference', 'received date'],
            sampleRows: [['USB mouse', 'office equipment', 'dell', '', 'piece', '5', '10', '8.50', 'main store', 'global supply', 'PO-1', '2026-01-10']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $consParsed = $consumableImporter->parse($tmpCons);
        @unlink($tmpCons);
        $this->assertSame([], $consParsed['fileErrors']);
        $this->assertSame([], $consParsed['rows'][0]['errors'] ?? []);
        $this->assertSame($officeCategory->id, $consParsed['rows'][0]['data']['category_id']);
        $this->assertSame($brand->id, $consParsed['rows'][0]['data']['brand_id']);
        $this->assertSame($location->id, $consParsed['rows'][0]['data']['storage_location_id']);
        $this->assertSame('Global Supply', $consParsed['rows'][0]['data']['supplier']);
    }

    public function test_employee_and_asset_imports_show_preview_check_duplicates_and_enforce_row_policies(): void
    {
        Mail::fake();
        Storage::fake('local');
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'tls', 'mail.mailers.smtp.port' => 587]);

        $admin = $this->createAdmin();
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Asset::query()->create([
            'category_id' => Category::query()->value('id'),
            'asset_code' => 'AST-DUP-1',
            'serial_number' => 'SN-DUP-1',
            'name' => 'Existing Laptop',
            'status' => 'available',
            'condition' => 'good',
        ]);

        // 1. Employee preview: 1 valid row + 1 duplicate employee_code/email row -> partial import allowed!
        $empBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'phone'],
            sampleRows: [
                ['emp-901', 'Nilar Win', 'nilar.win@gmail.com', '09781111111'],
                ['EMP-901', 'Dup Win', 'NILAR.WIN@gmail.com', '09782222222'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $empPreview = $this->actingAs($admin)->post(route('admin.users.import.preview'), [
            'employee_file' => UploadedFile::fake()->createWithContent('emp-preview.xlsx', $empBinary),
        ]);
        $empPreview->assertRedirect();
        $empUrl = (string) $empPreview->headers->get('Location');
        $this->get($empUrl)
            ->assertOk()
            ->assertSeeText('Nilar Win')
            ->assertSeeText("Employee code 'EMP-901' duplicates Row 2 in this file.")
            ->assertSeeText("Email 'nilar.win@gmail.com' duplicates Row 2 in this file.")
            ->assertSeeText('Import 1 valid row');
        $this->assertSame(1, User::query()->count(), 'Preview must not insert employees before confirmation.');

        parse_str((string) parse_url($empUrl, PHP_URL_QUERY), $empQuery);
        $this->post(route('admin.users.import.confirm'), ['token' => $empQuery['token']])
            ->assertRedirect(route('admin.users'));
        $this->assertDatabaseHas('employees', ['employee_code' => 'EMP-901', 'email' => 'nilar.win@gmail.com']);
        $this->assertSame(2, User::query()->count());

        // 2. Asset preview: duplicate serial_number + bad date format blocks entire import (all-or-nothing)!
        $assetBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status'],
            sampleRows: [
                ['Good Laptop', 'AST-NEW-1', 'Laptop', 'SN-NEW-1', '', '2026-01-10', '500.00', 'Good', 'Available'],
                ['Bad Laptop', 'AST-DUP-1', 'Laptop', 'SN-DUP-1', '', '10/01/2026', '500.00', 'Good', 'Available'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $assetPreview = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('asset-preview.xlsx', $assetBinary),
        ]);
        $assetPreview->assertRedirect();
        $assetUrl = (string) $assetPreview->headers->get('Location');
        $this->get($assetUrl)
            ->assertOk()
            ->assertSeeText('all-or-nothing')
            ->assertSeeText("Asset code 'AST-DUP-1' is already used by Existing Laptop. Enter a unique asset code.")
            ->assertSeeText("Serial number 'SN-DUP-1' is already used by AST-DUP-1 (Existing Laptop). Enter a unique serial number.")
            ->assertSeeText("Invalid Purchase Date '10/01/2026'. Use YYYY-MM-DD format");
        $this->assertSame(1, Asset::query()->count());

        parse_str((string) parse_url($assetUrl, PHP_URL_QUERY), $assetQuery);
        $this->post(route('admin.assets.import.confirm'), ['token' => $assetQuery['token']])
            ->assertRedirect(route('admin.assets.import.index', ['token' => $assetQuery['token']]))
            ->assertSessionHasErrors('csv_file');
        $this->assertSame(1, Asset::query()->count(), 'All-or-nothing must prevent creating partial assets.');
    }

    public function test_asset_import_rejects_unknown_brand_and_mismatched_item_brand_or_model(): void
    {
        Storage::fake('local');
        $admin = $this->createAdmin();

        $laptop = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Category::query()->create(['code' => 'MOBILE', 'name' => 'Mobile Phone']);
        $dell = Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell']);
        Brand::query()->create(['name' => 'Acer', 'normalized_name' => 'acer']);

        // Existing catalog record: Dell Latitude 5440 is a Laptop by Dell, model Latitude 5440.
        CatalogItem::resolve($laptop->id, 'Dell Latitude 5440', $dell->id, 'Latitude 5440');

        $binary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [
                // Row 2: Wrong Item (Mobile Phone instead of Laptop)
                ['Dell Latitude 5440', 'AST-ERR-1', 'Mobile Phone', 'SN-ERR-1', '', '2026-01-10', '1000', 'Good', 'Available', 'Dell', 'Latitude 5440'],
                // Row 3: Unknown / misspelled Brand
                ['Dell Latitude 5440', 'AST-ERR-2', 'Laptop', 'SN-ERR-2', '', '2026-01-10', '1000', 'Good', 'Available', 'Delll', 'Latitude 5440'],
                // Row 4: Wrong Brand (Acer instead of Dell)
                ['Dell Latitude 5440', 'AST-ERR-3', 'Laptop', 'SN-ERR-3', '', '2026-01-10', '1000', 'Good', 'Available', 'Acer', 'Latitude 5440'],
                // Row 5: Wrong Model (Swift 3 instead of Latitude 5440)
                ['Dell Latitude 5440', 'AST-ERR-4', 'Laptop', 'SN-ERR-4', '', '2026-01-10', '1000', 'Good', 'Available', 'Dell', 'Swift 3'],
                // Row 6: Brand-new model whose Brand conflicts with Asset name
                ['Dell XPS 15', 'AST-ERR-5', 'Laptop', 'SN-ERR-5', '', '2026-01-10', '1500', 'Good', 'Available', 'Acer', 'XPS 15'],
                // Row 7: Valid new Acer Swift 3 row -> should have zero errors
                ['Acer Swift 3', 'AST-OK-1', 'Laptop', 'SN-OK-1', '', '2026-01-10', '1200', 'Good', 'Available', 'Acer', 'Swift 3'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );

        $previewRes = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('asset-mismatch.xlsx', $binary),
        ]);
        $previewRes->assertRedirect();

        $this->get((string) $previewRes->headers->get('Location'))
            ->assertOk()
            ->assertSeeText("Item 'Mobile Phone' does not match 'Dell Latitude 5440' (expected Item: Laptop).")
            ->assertSeeText("Brand 'Delll' was not found. Add it in Brands first (Similar: Dell).")
            ->assertSeeText("Brand 'Acer' does not match 'Dell Latitude 5440' (expected Brand: Dell).")
            ->assertSeeText("Model 'Swift 3' does not match 'Dell Latitude 5440' (expected Model: Latitude 5440).")
            ->assertSeeText("Brand 'Acer' does not match 'Dell' in Asset name 'Dell XPS 15'.")
            ->assertSeeText('Acer · Swift 3')
            ->assertSeeText('✓ Valid');

        $this->assertDatabaseMissing('brands', ['normalized_name' => 'delll']);
        $this->assertSame(0, Asset::query()->count());
    }
}
