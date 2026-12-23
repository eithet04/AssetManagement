<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Brand;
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

        $zip = new ZipArchive();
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
        $reader = new EmployeeSpreadsheetReader(new SpreadsheetReader());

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
        $this->expectExceptionMessage('Unknown or wrongly capitalized columns (case-sensitive): wrong_column');
        $reader->rows($badFile);
    }

    public function test_all_four_imports_enforce_strict_case_sensitive_headers_and_values(): void
    {
        $admin = $this->createAdmin();
        Department::query()->create(['code' => 'ENG', 'name' => 'Engineering']);
        JobTitle::query()->create(['name' => 'Senior Engineer', 'normalized_name' => 'senior engineer']);
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop']);
        Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell']);
        Location::query()->create(['name' => 'Main Store']);
        Supplier::query()->create(['name' => 'Global Supply', 'normalized_name' => 'global supply']);

        // 1. Employee import: wrong header casing rejected
        $badEmpHeader = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['Employee_Code', 'full_name', 'email'],
            sampleRows: [['EMP-0001', 'Aye Chan', 'aye@gmail.com']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $this->actingAs($admin)
            ->post(route('admin.users.import'), [
                'employee_file' => UploadedFile::fake()->createWithContent('emp-header.xlsx', $badEmpHeader),
            ])
            ->assertSessionHasErrors('employee_file');

        // 1b. Employee import: wrong value casing rejected with exact-case suggestions
        $badEmpValues = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'phone', 'department', 'job_title', 'role'],
            sampleRows: [['emp-0001', 'Aye Chan', 'Aye@gmail.com', '09785671086', 'engineering', 'senior engineer', 'EMPLOYEE']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $empResponse = $this->actingAs($admin)
            ->post(route('admin.users.import'), [
                'employee_file' => UploadedFile::fake()->createWithContent('emp-values.xlsx', $badEmpValues),
            ]);
        $empErrors = implode(' | ', (array) $empResponse->getSession()->get('import_failures', []));
        $this->assertStringContainsString('UPPERCASE', $empErrors);
        $this->assertStringContainsString('lowercase', $empErrors);
        $this->assertStringContainsString("Use 'Engineering'", $empErrors);
        $this->assertStringContainsString("Use 'Senior Engineer'", $empErrors);
        $this->assertStringContainsString("Use 'Employee'", $empErrors);

        // 2. Asset import: wrong header casing rejected
        $badAssetHeader = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status'],
            sampleRows: [['Dell XPS', 'AST-2001', 'Laptop', 'SN-2001', 'Main Store', '2026-01-10', '900.00', 'Good', 'Available']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $this->actingAs($admin)
            ->post(route('admin.assets.import'), [
                'csv_file' => UploadedFile::fake()->createWithContent('asset-header.xlsx', $badAssetHeader),
            ])
            ->assertSessionHasErrors('csv_file', null, 'import');

        // 2b. Asset import: wrong value casing rejected with exact-case suggestions
        $badAssetValues = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [['Dell XPS', 'AST-2002', 'laptop', 'SN-2002', 'main store', '2026-01-10', '900.00', 'good', 'available', 'dell', 'XPS']],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $assetResponse = $this->actingAs($admin)
            ->post(route('admin.assets.import'), [
                'csv_file' => UploadedFile::fake()->createWithContent('asset-values.xlsx', $badAssetValues),
            ]);
        $assetResponse->assertSessionHasErrors('csv_file', null, 'import');
        $assetErrors = implode(' | ', session('errors')->getBag('import')->get('csv_file'));
        $this->assertStringContainsString("Use 'Good'", $assetErrors);
        $this->assertStringContainsString("Use 'Available'", $assetErrors);
        $this->assertStringContainsString("Use 'Laptop'", $assetErrors);
        $this->assertStringContainsString("Use 'Main Store'", $assetErrors);
        $this->assertStringContainsString("Use 'Dell'", $assetErrors);

        // 3. Purchase import: wrong header casing + wrong value casing
        $purchaseImporter = app(\App\Actions\Purchases\PurchaseCsvImport::class);
        $tmpHeader = tempnam(sys_get_temp_dir(), 'pur_h_').'.xlsx';
        file_put_contents($tmpHeader, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Purchases',
            headers: ['item name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description'],
            sampleRows: [['Latitude', 'Laptop', 'Dell', '5440', '1', '850.00', 'Global Supply', 'PO-1', '2026-01-10', '']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $purHeaderParsed = $purchaseImporter->parse($tmpHeader);
        @unlink($tmpHeader);
        $this->assertNotEmpty($purHeaderParsed['fileErrors']);
        $this->assertStringContainsString('case-sensitive', implode(' ', $purHeaderParsed['fileErrors']));

        $tmpValues = tempnam(sys_get_temp_dir(), 'pur_v_').'.xlsx';
        file_put_contents($tmpValues, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Purchases',
            headers: ['Item Name', 'Item', 'Brand', 'Model', 'Quantity', 'Unit Cost', 'Supplier', 'Purchase Order Reference', 'Received Date', 'Description'],
            sampleRows: [['Latitude', 'laptop', 'dell', '5440', '1', '850.00', 'global supply', 'PO-1', '2026-01-10', '']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $purValuesParsed = $purchaseImporter->parse($tmpValues);
        @unlink($tmpValues);
        $purErrors = implode(' | ', $purValuesParsed['rows'][0]['errors'] ?? []);
        $this->assertStringContainsString("Use 'Laptop'", $purErrors);
        $this->assertStringContainsString("Use 'Dell'", $purErrors);
        $this->assertStringContainsString("Use 'Global Supply'", $purErrors);

        // 4. Consumable import: wrong header casing + wrong value casing
        $consumableImporter = app(\App\Actions\Consumables\ConsumableCsvImport::class);
        $tmpConsHeader = tempnam(sys_get_temp_dir(), 'con_h_').'.xlsx';
        file_put_contents($tmpConsHeader, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Consumables',
            headers: ['item name', 'Item Type', 'Brand', 'Description', 'Unit', 'Minimum Stock', 'Opening Quantity', 'Unit Cost', 'Storage Location', 'Supplier', 'Purchase Reference', 'Received Date'],
            sampleRows: [['USB mouse', 'Laptop', 'Dell', '', 'piece', '5', '10', '8.50', 'Main Store', 'Global Supply', 'PO-1', '2026-01-10']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $consHeaderParsed = $consumableImporter->parse($tmpConsHeader);
        @unlink($tmpConsHeader);
        $this->assertNotEmpty($consHeaderParsed['fileErrors']);
        $this->assertStringContainsString('case-sensitive', implode(' ', $consHeaderParsed['fileErrors']));

        $tmpConsValues = tempnam(sys_get_temp_dir(), 'con_v_').'.xlsx';
        file_put_contents($tmpConsValues, XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Consumables',
            headers: \App\Actions\Consumables\ConsumableCsvImport::HEADERS,
            sampleRows: [['USB mouse', 'laptop', 'dell', '', 'piece', '5', '10', '8.50', 'main store', 'global supply', 'PO-1', '2026-01-10']],
            guideTitle: 'Guide',
            columnGuide: [],
        ));
        $consValuesParsed = $consumableImporter->parse($tmpConsValues);
        @unlink($tmpConsValues);
        $consErrors = implode(' | ', $consValuesParsed['rows'][0]['errors'] ?? []);
        $this->assertStringContainsString("Use 'Laptop'", $consErrors);
        $this->assertStringContainsString("Use 'Dell'", $consErrors);
        $this->assertStringContainsString("Use 'Main Store'", $consErrors);
        $this->assertStringContainsString("Use 'Global Supply'", $consErrors);
    }
}
