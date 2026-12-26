<?php

namespace Tests\Feature;

use App\Actions\Consumables\ConsumableCsvImport;
use App\Actions\Purchases\PurchaseCsvImport;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetRequest;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Location;
use App\Models\MaintenanceProblemType;
use App\Models\MaintenanceRecord;
use App\Models\Permission;
use App\Models\PurchaseMaster;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use App\Support\XlsxTemplateBuilder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class SupervisorChecklistVerificationTest extends TestCase
{
    use RefreshDatabase;

    private function seedRoles(): void
    {
        $this->seed(RoleSeeder::class);
    }

    private function createUserWithRole(string $slug, string $name, string $email, ?Department $department = null): User
    {
        $role = Role::query()->where('slug', $slug)->firstOrFail();
        $user = User::factory()->create([
            'name' => $name,
            'email' => $email,
            'role_id' => $role->id,
            'is_active' => true,
            'must_change_password' => false,
        ]);
        $employee = Employee::createForUser($user);
        if ($department !== null) {
            $employee->update(['department_id' => $department->id]);
        }

        return $user->fresh(['role', 'employee']);
    }

    public function test_all_four_imports_share_unified_stepper_dropzone_and_error_workbook_export(): void
    {
        Storage::fake('local');
        Mail::fake();
        config(['mail.default' => 'smtp', 'mail.mailers.smtp.scheme' => 'tls', 'mail.mailers.smtp.port' => 587]);

        $this->seedRoles();
        $admin = $this->createUserWithRole(User::ROLE_ADMIN, 'Ei Thet', 'ei.thet@gmail.com');

        // All 4 import entry pages show the unified drag-and-drop dropzone and Excel template action.
        foreach ([
            route('admin.users.import.index'),
            route('admin.assets.import.index'),
            route('operations.purchases.import'),
            route('operations.consumables.import.index'),
        ] as $url) {
            $this->actingAs($admin)->get($url)
                ->assertOk()
                ->assertSee('data-import-dropzone', false)
                ->assertSeeText('Excel template')
                ->assertSeeText('Upload Excel or CSV');
        }

        // Seed realistic master data and existing holder records.
        $dept = Department::query()->create(['code' => 'FIN', 'name' => 'Finance', 'is_active' => true]);
        JobTitle::query()->create(['name' => 'Maintenance Technician', 'normalized_name' => 'maintenance technician', 'is_active' => true]);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        $brand = Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell', 'is_active' => true]);
        $location = Location::query()->create(['name' => 'Yangon HQ', 'is_active' => true]);
        Supplier::query()->create(['name' => 'KMD Myanmar', 'normalized_name' => 'kmd myanmar', 'is_active' => true]);

        $existingUser = $this->createUserWithRole(User::ROLE_EMPLOYEE, 'Aye Min', 'aye.min@gmail.com', $dept);
        $existingUser->employee->update([
            'employee_code' => 'EMP-0003',
            'first_name' => 'Aye',
            'last_name' => 'Min',
            'phone' => '+959785671086',
        ]);

        // 1. Employee import preview: mixed 1 valid + 1 invalid/duplicate row.
        $empBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Employees',
            headers: ['employee_code', 'full_name', 'email', 'phone', 'department', 'job_title', 'role'],
            sampleRows: [
                ['emp-0201', 'Thura Aung', 'THURA.AUNG@gmail.com', '09791234567', 'finance', 'maintenance technician', 'employee'],
                ['EMP-0202', 'Hnin Wai', 'hnin.wai@gmail.com', '+959785671086', 'Finance', 'Maintenance Tech', 'Employee'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );

        $empPreviewRes = $this->actingAs($admin)->post(route('admin.users.import.preview'), [
            'employee_file' => UploadedFile::fake()->createWithContent('employees-mixed.xlsx', $empBinary),
        ])->assertRedirect();

        $empPreviewUrl = (string) $empPreviewRes->headers->get('Location');
        parse_str((string) parse_url($empPreviewUrl, PHP_URL_QUERY), $empQuery);
        $empToken = $empQuery['token'];

        $this->actingAs($admin)->get($empPreviewUrl)
            ->assertOk()
            ->assertSeeText('Total 2')
            ->assertSeeText('Valid 1')
            ->assertSeeText('Error 1')
            ->assertSeeText('✓ Valid')
            ->assertSeeText('Duplicate')
            ->assertSeeText('✕ Invalid')
            ->assertSeeText('EMP-0003 (Aye Min)')
            ->assertSeeText('Similar: Maintenance Technician')
            ->assertSeeText('Import 1 valid row')
            ->assertSee('import-cell-error', false)
            ->assertSeeText('Download error rows (.xlsx)');

        // Download employee error workbook (.xlsx) -> Sheet 1 has clean headers & only the error row, Sheet 2 has Error Details.
        $empErrorDownload = $this->actingAs($admin)->get(route('admin.users.import.errors', ['token' => $empToken]));
        $empErrorDownload->assertOk();
        $tmpErr = tempnam(sys_get_temp_dir(), 'emp_err_');
        file_put_contents($tmpErr, $empErrorDownload->streamedContent());
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($tmpErr) === true);
        $sheet1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
        $sheet2 = (string) $zip->getFromName('xl/worksheets/sheet2.xml');
        $workbook = (string) $zip->getFromName('xl/workbook.xml');
        $zip->close();
        @unlink($tmpErr);

        $this->assertStringContainsString('name="Error Details"', $workbook);
        $this->assertStringContainsString('EMP-0202', $sheet1);
        $this->assertStringNotContainsString('EMP-0201', $sheet1);
        $this->assertStringContainsString('EMP-0003 (Aye Min)', $sheet2);

        // 2. Asset import preview: 1 valid row + 1 row with swapped date (2026-25-11) -> single-line suggestion + disabled button.
        $assetBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [
                ['Dell Latitude 5440', 'AST-2001', 'Laptop', 'SN-2001', 'Yangon HQ', '2026-11-24', '1250.00', 'Good', 'Available', 'Dell', 'Latitude 5440'],
                ['Dell Latitude 5440', 'AST-2002', 'Laptop', 'SN-2002', 'Yangon HQ', '2026-25-11', '1250.00', 'Good', 'Available', 'Dell', 'Latitude 5440'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );

        $assetPreviewRes = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('assets-mixed.xlsx', $assetBinary),
        ])->assertRedirect();

        $assetPreviewUrl = (string) $assetPreviewRes->headers->get('Location');
        parse_str((string) parse_url($assetPreviewUrl, PHP_URL_QUERY), $assetQuery);

        $this->actingAs($admin)->get($assetPreviewUrl)
            ->assertOk()
            ->assertSeeText('Total 2')
            ->assertSeeText('Valid 1')
            ->assertSeeText('Error 1')
            ->assertSeeText('✓ Valid')
            ->assertSeeText('✕ Invalid')
            ->assertSeeText("Invalid Purchase Date '2026-25-11'. Use YYYY-MM-DD format (e.g. 2026-11-25).")
            ->assertDontSeeText('must match the format Y-m-d')
            ->assertSee('disabled', false)
            ->assertSeeText('Download error rows (.xlsx)');

        $this->actingAs($admin)->get(route('admin.assets.import.errors', ['token' => $assetQuery['token']]))
            ->assertOk();

        // 3. Purchase import preview + error workbook download.
        $purchaseBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Purchases',
            headers: PurchaseCsvImport::HEADERS,
            sampleRows: [
                ['Dell Latitude 5440', 'Laptop', 'Dell', '5440', '2', '1200.00', 'KMD Myanmar', 'PO-2026-100', '2026-11-20', 'Finance laptops'],
                ['Dell Latitude 5440', 'Laptoop', 'Dell', '5440', '2', '1200.00', 'KMD Myanmar', 'PO-2026-101', '2026-25-11', 'Bad row'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $purRes = $this->actingAs($admin)->post(route('operations.purchases.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('purchases-mixed.xlsx', $purchaseBinary),
        ])->assertRedirect();
        parse_str((string) parse_url((string) $purRes->headers->get('Location'), PHP_URL_QUERY), $purQuery);

        $this->actingAs($admin)->get((string) $purRes->headers->get('Location'))
            ->assertOk()
            ->assertSeeText('Import 1 valid row')
            ->assertSeeText('Similar: Laptop')
            ->assertSeeText('2026-11-25');

        $this->actingAs($admin)->get(route('operations.purchases.import.errors', ['token' => $purQuery['token']]))
            ->assertOk();

        // 4. Consumable import preview + error workbook download + Item Type & Brand cross-validation.
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment', 'is_active' => true]);
        Brand::query()->create(['name' => 'Logitech', 'normalized_name' => 'logitech', 'is_active' => true]);
        $consBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Consumables',
            headers: ConsumableCsvImport::HEADERS,
            sampleRows: [
                ['Logitech M185 Mouse', 'Office Equipment', 'Logitech', 'Wireless mouse', 'piece', '5', '10', '15.00', 'Yangon HQ', 'KMD Myanmar', 'CONS-100', '2026-11-20'],
                ['Logitech K120 Keyboard', 'Laptoop', 'Dell', 'USB keyboard', 'piece', '5', '10', '18.00', 'Yangon HQ', 'KMD Myanmar', 'CONS-101', '2026-25-11'],
                ['Cat6 Patch Cable 3m', 'Laptop', 'Dell', 'Ethernet cable', 'piece', '5', '10', '6.00', 'Yangon HQ', 'KMD Myanmar', 'CONS-102', '2026-11-21'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $consRes = $this->actingAs($admin)->post(route('operations.consumables.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('consumables-mixed.xlsx', $consBinary),
        ])->assertRedirect();
        parse_str((string) parse_url((string) $consRes->headers->get('Location'), PHP_URL_QUERY), $consQuery);

        $this->actingAs($admin)->get((string) $consRes->headers->get('Location'))
            ->assertOk()
            ->assertSeeText('Similar: Laptop')
            ->assertSeeText('2026-11-25')
            ->assertSeeText("Item Type 'Laptop' does not match 'Cat6 Patch Cable 3m' (Suggested: Office Equipment).")
            ->assertSeeText('Download error rows (.xlsx)');

        $this->actingAs($admin)->get(route('operations.consumables.import.errors', ['token' => $consQuery['token']]))
            ->assertOk();

        $this->assertSame(0, Asset::query()->count());
        $this->assertSame(0, PurchaseMaster::query()->count());
        $this->assertSame(0, ConsumableItem::query()->count());
    }

    public function test_double_upload_marks_all_rows_duplicate_and_confirm_revalidates_fresh_database_state(): void
    {
        Storage::fake('local');
        $this->seedRoles();
        $admin = $this->createUserWithRole(User::ROLE_ADMIN, 'Ei Thet', 'ei.thet@gmail.com');
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        Brand::query()->create(['name' => 'Dell', 'normalized_name' => 'dell', 'is_active' => true]);
        Location::query()->create(['name' => 'Yangon HQ', 'is_active' => true]);

        $validAssetBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [
                ['Dell Latitude 5440', 'AST-5001', 'Laptop', 'SN-5001', 'Yangon HQ', '2026-11-20', '1250.00', 'Good', 'Available', 'Dell', 'Latitude 5440'],
                ['Dell Latitude 5440', 'AST-5002', 'Laptop', 'SN-5002', 'Yangon HQ', '2026-11-20', '1250.00', 'Good', 'Available', 'Dell', 'Latitude 5440'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );

        // First upload: preview -> confirm succeeds cleanly.
        $firstPreview = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('batch.xlsx', $validAssetBinary),
        ])->assertRedirect();
        parse_str((string) parse_url((string) $firstPreview->headers->get('Location'), PHP_URL_QUERY), $q1);

        $this->actingAs($admin)->post(route('admin.assets.import.confirm'), ['token' => $q1['token']])
            ->assertRedirect(route('operations.assets'));
        $this->assertSame(2, Asset::query()->count());

        // Second upload of the EXACT same file: 100% of rows show Duplicate (0 valid).
        $secondPreview = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('batch.xlsx', $validAssetBinary),
        ])->assertRedirect();

        $this->actingAs($admin)->get((string) $secondPreview->headers->get('Location'))
            ->assertOk()
            ->assertSeeText('Total 2')
            ->assertSeeText('Valid 0')
            ->assertSeeText('Error 2')
            ->assertSeeText('Duplicate')
            ->assertSeeText("Asset code 'AST-5001' is already used by Dell Latitude 5440. Enter a unique asset code.")
            ->assertSeeText("Asset code 'AST-5002' is already used by Dell Latitude 5440. Enter a unique asset code.");

        // Fresh DB re-validation on Confirm: stage a clean row, then another user inserts AST-5003 before Confirm.
        $raceBinary = XlsxTemplateBuilder::buildBinary(
            dataSheetName: 'Assets',
            headers: ['Asset', 'Asset code', 'Item', 'Serial number', 'Location', 'Purchase Date', 'Purchase Cost', 'Condition', 'Status', 'Brand', 'Model'],
            sampleRows: [
                ['Dell Latitude 5440', 'AST-5003', 'Laptop', 'SN-5003', 'Yangon HQ', '2026-11-20', '1250.00', 'Good', 'Available', 'Dell', 'Latitude 5440'],
            ],
            guideTitle: 'Guide',
            columnGuide: [],
        );
        $racePreview = $this->actingAs($admin)->post(route('admin.assets.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('race.xlsx', $raceBinary),
        ])->assertRedirect();
        parse_str((string) parse_url((string) $racePreview->headers->get('Location'), PHP_URL_QUERY), $qRace);

        // Concurrent insert happens while user was looking at Preview.
        Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-5003',
            'serial_number' => 'SN-5003',
            'name' => 'Dell Latitude 5440',
            'status' => 'available',
            'condition' => 'good',
        ]);

        // Confirm MUST re-validate against live DB and reject cleanly.
        $this->actingAs($admin)->post(route('admin.assets.import.confirm'), ['token' => $qRace['token']])
            ->assertRedirect(route('admin.assets.import.index', ['token' => $qRace['token']]))
            ->assertSessionHasErrors('csv_file');
        $this->assertSame(3, Asset::query()->count());
    }

    public function test_data_scope_enforces_own_only_department_only_and_null_department_manager_boundaries(): void
    {
        $this->seedRoles();
        $deptFin = Department::query()->create(['code' => 'FIN', 'name' => 'Finance', 'is_active' => true]);
        $deptOps = Department::query()->create(['code' => 'OPS', 'name' => 'Operations', 'is_active' => true]);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);

        $admin = $this->createUserWithRole(User::ROLE_ADMIN, 'Ei Thet', 'ei.thet@gmail.com');
        $finManager = $this->createUserWithRole(User::ROLE_MANAGER, 'U Kyaw Min', 'kyaw.min@gmail.com', $deptFin);
        $orphanManager = $this->createUserWithRole(User::ROLE_MANAGER, 'Daw Hla', 'daw.hla@gmail.com', null);
        $finStaff = $this->createUserWithRole(User::ROLE_EMPLOYEE, 'Nilar Aye', 'nilar.aye@gmail.com', $deptFin);
        $opsStaff = $this->createUserWithRole(User::ROLE_EMPLOYEE, 'Min Thu', 'min.thu@gmail.com', $deptOps);

        $finAsset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-FIN-01',
            'name' => 'Finance ThinkPad T14',
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $finStaff->employee->id,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $finAsset->id,
            'assignment_type' => 'employee',
            'employee_id' => $finStaff->employee->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDays(5),
        ]);

        $opsAsset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-OPS-01',
            'name' => 'Operations Dell XPS 13',
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $opsStaff->employee->id,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $opsAsset->id,
            'assignment_type' => 'employee',
            'employee_id' => $opsStaff->employee->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDays(5),
        ]);

        $opsRequest = AssetRequest::query()->create([
            'requester_user_id' => $opsStaff->id,
            'category_id' => $category->id,
            'department_id' => $deptOps->id,
            'business_reason' => 'Dual screen analytics',
            'status' => 'pending',
        ]);

        // 1. Own-only user swapping URL IDs cannot view another employee's asset lifecycle.
        $this->actingAs($finStaff)->get(route('assets.lifecycle', $finAsset))->assertOk();
        $this->actingAs($finStaff)->get(route('assets.lifecycle', $opsAsset))->assertForbidden();

        // 2. Department-only Manager can view own department asset lifecycle, but is blocked (403) on other department asset/status/request.
        $this->actingAs($finManager)->get(route('assets.lifecycle', $finAsset))->assertOk();
        $this->actingAs($finManager)->get(route('assets.lifecycle', $opsAsset))->assertForbidden();
        $this->actingAs($finManager)->put(route('operations.status.update', $opsAsset), [
            'condition' => 'fair',
            'status' => 'assigned',
        ])->assertForbidden();
        $this->actingAs($finManager)->get(route('operations.requests.show', $opsRequest))->assertForbidden();

        // Department-only Manager Reports & PDF only contain Finance assets, never Operations assets.
        $this->actingAs($finManager)->get(route('operations.reports', ['type' => 'assets']))
            ->assertOk()
            ->assertSeeText('AST-FIN-01')
            ->assertDontSeeText('AST-OPS-01');

        // Department-only Manager Dashboard only counts Finance assets (1 assigned, 0 pending requests), not Operations.
        $this->actingAs($finManager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertViewHas('statusCounts', fn ($counts): bool => ($counts['assigned'] ?? 0) === 1 && collect($counts)->sum() === 1)
            ->assertViewHas('pendingRequestCount', 0)
            ->assertDontSeeText('AST-OPS-01')
            ->assertDontSeeText('Dual screen analytics');

        // 3. Manager with NULL department sees 0 records on Dashboard and gets 403 on Operations/Reports/Lifecycle.
        $this->actingAs($orphanManager)->get(route('manager.dashboard'))
            ->assertOk()
            ->assertViewHas('statusCounts', fn ($counts): bool => collect($counts)->sum() === 0)
            ->assertViewHas('pendingRequestCount', 0)
            ->assertDontSeeText('AST-FIN-01')
            ->assertDontSeeText('AST-OPS-01')
            ->assertDontSeeText('Dual screen analytics');
        $this->actingAs($orphanManager)->get(route('assets.lifecycle', $finAsset))->assertForbidden();
        $this->actingAs($orphanManager)->get(route('operations.reports', ['type' => 'assets']))->assertForbidden();
    }

    public function test_custom_role_with_maintenance_manage_permission_receives_maintenance_notifications_without_it_wording(): void
    {
        $this->seedRoles();
        $dept = Department::query()->create(['code' => 'OPS', 'name' => 'Operations', 'is_active' => true]);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        $problemType = MaintenanceProblemType::query()->create([
            'code' => 'battery_issue',
            'name' => 'Battery Issue',
            'normalized_name' => 'battery issue',
            'is_active' => true,
        ]);

        // Create a brand-new custom role (NOT Administrator / Asset Controller) with maintenance.manage permission.
        $customRole = Role::query()->create([
            'slug' => 'facility_maintenance_lead',
            'name' => 'Facility Maintenance Lead',
            'description' => 'Custom role created in RBAC to oversee maintenance requests',
            'data_scope' => Role::SCOPE_ALL,
            'is_system' => false,
            'is_active' => true,
        ]);
        $permissionIds = Permission::query()
            ->whereIn('slug', ['maintenance.manage', 'maintenance.view'])
            ->pluck('id')
            ->all();
        $customRole->permissions()->sync($permissionIds);

        $customLead = $this->createUserWithRole('facility_maintenance_lead', 'Ko Zaw Lin', 'zaw.lin@gmail.com', $dept);
        $technician = $this->createUserWithRole(User::ROLE_IT_TECHNICIAN, 'Hnin', 'hnin.tech@gmail.com', $dept);
        $employee = $this->createUserWithRole(User::ROLE_EMPLOYEE, 'May Thu', 'may.thu@gmail.com', $dept);

        // Maintenance Technician portal uses /maintenance-technician (and legacy /it-technician redirects cleanly).
        $this->actingAs($technician)->get('/maintenance-technician')->assertOk();
        $this->actingAs($technician)->get('/it-technician')->assertRedirect('/maintenance-technician');

        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-MNT-01',
            'name' => 'HP EliteBook 840',
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $employee->employee->id,
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'assignment_type' => 'employee',
            'employee_id' => $employee->employee->id,
            'assigned_by_user_id' => $customLead->id,
            'assigned_at' => now()->subDays(2),
        ]);

        // Employee submits a maintenance report -> BOTH custom role (maintenance.manage) AND Maintenance Technician (maintenance.inspect) receive notifications!
        $this->actingAs($employee)->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id,
            'problem_type' => $problemType->code,
            'description' => 'Battery drains from 100% to 15% within 30 minutes.',
        ])->assertRedirect();

        $notification = $customLead->notifications()->latest()->first();
        $this->assertNotNull($notification, 'Custom role with maintenance.manage permission must receive maintenance notifications.');
        $this->assertSame('maintenance_report', $notification->data['kind']);
        $this->assertStringContainsString('AST-MNT-01', $notification->data['message']);
        $this->assertStringNotContainsString('by IT', $notification->data['message']);

        $techNotification = $technician->notifications()->latest()->first();
        $this->assertNotNull($techNotification, 'Maintenance Technician (maintenance.inspect) must receive maintenance report notifications.');
        $this->assertSame('maintenance_report', $techNotification->data['kind']);
        $this->assertStringContainsString('AST-MNT-01', $techNotification->data['message']);

        // Approve and complete maintenance as the custom role and verify zero "by IT" wording.
        $record = MaintenanceRecord::query()->latest('id')->firstOrFail();
        $this->actingAs($customLead)->put(route('operations.maintenance.approve', $record))
            ->assertRedirect(route('operations.maintenance'));
        $this->actingAs($customLead)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'assigned',
            'cost' => '45.00',
            'repair_description' => 'Replaced battery cell.',
            'handover_remarks' => 'Returned in good working condition.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $empNotif = $employee->notifications()->where('data->kind', 'maintenance_completed')->latest()->first();
        $this->assertNotNull($empNotif);
        $this->assertStringNotContainsString('by IT', (string) ($empNotif->data['title'] ?? ''));
        $this->assertStringNotContainsString('by IT', (string) ($empNotif->data['message'] ?? ''));
    }
}
