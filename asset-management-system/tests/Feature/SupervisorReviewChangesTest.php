<?php

namespace Tests\Feature;

use App\Actions\Consumables\ConsumableCsvImport;
use App\Models\Asset;
use App\Models\AssetAssignment;
use App\Models\AssetDisposal;
use App\Models\Brand;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Department;
use App\Models\DisposalMethod;
use App\Models\Employee;
use App\Models\JobTitle;
use App\Models\Location;
use App\Models\MaintenanceRecord;
use App\Models\Role;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupervisorReviewChangesTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $roleSlug, array $attributes = [], ?Department $department = null): User
    {
        $role = Role::query()->firstOrCreate(
            ['slug' => $roleSlug],
            ['name' => str($roleSlug)->replace('_', ' ')->headline()->toString()],
        );

        $user = User::factory()->create([
            'role_id' => $role->id,
            'is_active' => true,
            'must_change_password' => false,
            ...$attributes,
        ]);

        if ($roleSlug !== User::ROLE_ADMIN) {
            $employee = Employee::createForUser($user);
            if ($department) {
                $employee->update(['department_id' => $department->id]);
            }
        }

        return $user->fresh(['role', 'employee']);
    }

    public function test_asset_assign_ui_orders_fields_correctly_and_uses_date_only_across_transactions(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        $location = Location::query()->create(['code' => 'HQ', 'name' => 'HQ', 'is_active' => true]);
        $employeeUser = $this->makeUser(User::ROLE_EMPLOYEE);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'location_id' => $location->id,
            'asset_code' => 'AST-9001',
            'name' => 'ThinkPad T14',
            'status' => 'available',
            'condition' => 'good',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $response = $this->actingAs($admin)->get(route('operations.assignments'))->assertOk();
        $html = $response->getContent();

        $this->assertStringNotContainsString('type="datetime-local"', $html);
        // Available assets are NOT pre-dumped into the Assign modal DOM (loaded lazily via AJAX).
        $this->assertStringNotContainsString('data-asset-option', $html);
        $posAssignTo = strpos($html, 'name="assignment_type"');
        $posEmployee = strpos($html, 'name="employee_id"');
        $posItemFilter = strpos($html, 'name="assign_category_id"');
        $posAssetPicker = strpos($html, 'data-available-assets-url');
        $posDate = strpos($html, 'name="assigned_at"');
        $posRemarks = strpos($html, 'name="remarks"');

        $this->assertNotFalse($posAssignTo);
        $this->assertTrue($posAssignTo < $posEmployee && $posEmployee < $posItemFilter && $posItemFilter < $posAssetPicker);
        $this->assertTrue($posAssetPicker < $posDate && $posDate < $posRemarks);

        // AJAX endpoint returns only matching available assets for the chosen item & search query.
        $this->actingAs($admin)
            ->getJson(route('operations.assignments.available-assets', ['category_id' => $category->id, 'q' => '9001']))
            ->assertOk()
            ->assertJsonPath('total', 1)
            ->assertJsonPath('has_more', false)
            ->assertJsonPath('data.0.asset_code', 'AST-9001');

        // Date-only assignment, transfer, and return on the same day all succeed.
        $today = now()->toDateString();
        $this->actingAs($admin)->post(route('operations.assignments.store'), [
            'asset_ids' => [$asset->id],
            'assignment_type' => 'employee',
            'employee_id' => $employeeUser->employee->id,
            'assigned_at' => $today,
            'remarks' => 'Date-only test',
        ])->assertRedirect();

        $assignment = AssetAssignment::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->actingAs($admin)->post(route('operations.returns.store', $assignment), [
            'returned_at' => $today,
            'return_location_id' => $location->id,
            'returned_condition' => 'good',
            'next_status' => 'available',
            'remarks' => 'Same-day date-only return',
        ])->assertRedirect();

        $this->assertSame('available', $asset->fresh()->status);

        // Consumables page also has zero datetime-local inputs.
        $consumable = ConsumableItem::query()->create([
            'category_id' => $category->id,
            'name' => 'A4 Paper',
            'unit_of_measure' => 'ream',
            'minimum_stock' => 2,
            'current_stock' => 5,
            'is_active' => true,
        ]);
        $consumablesHtml = $this->actingAs($admin)->get(route('operations.consumables.index'))->assertOk()->getContent();
        $this->assertStringNotContainsString('type="datetime-local"', $consumablesHtml);
        $this->assertNotNull($consumable);
    }

    public function test_disposal_methods_are_managed_as_master_data_and_enforced_on_disposal(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $category = Category::query()->create(['code' => 'PRINTER', 'name' => 'Printer', 'is_active' => true]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-9100',
            'name' => 'Old Printer',
            'status' => 'available',
            'condition' => 'damaged',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        // Seeded default methods exist.
        $this->assertGreaterThanOrEqual(5, DisposalMethod::query()->count());

        // Create a custom master disposal method.
        $this->actingAs($admin)->post(route('operations.disposal-methods.store'), [
            'name' => 'Public Auction',
            'description' => 'Sold via public auction',
            'is_active' => '1',
        ])->assertRedirect(route('operations.disposal-methods'));

        $auction = DisposalMethod::query()->where('name', 'Public Auction')->firstOrFail();

        // Record disposal using the master method ID.
        $this->actingAs($admin)->post(route('operations.disposals.store'), [
            'asset_id' => $asset->id,
            'disposal_method_id' => $auction->id,
            'disposed_at' => now()->toDateString(),
            'reason' => 'End of useful life',
            'confirm' => '1',
        ])->assertRedirect(route('operations.disposals'));

        $disposal = AssetDisposal::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame($auction->id, $disposal->disposal_method_id);
        $this->assertSame('Public Auction', $disposal->method_label);
        $this->assertSame('disposed', $asset->fresh()->status);

        // In-use disposal method cannot be deactivated.
        $this->actingAs($admin)->patch(route('operations.disposal-methods.toggle', $auction))
            ->assertSessionHasErrors();
        $this->assertTrue($auction->fresh()->is_active);

        // An unused disposal method can be deactivated and then cannot be chosen for new disposals.
        $this->actingAs($admin)->post(route('operations.disposal-methods.store'), [
            'name' => 'Vendor Buyback',
            'description' => 'Unused method for deactivation check',
            'is_active' => '1',
        ])->assertRedirect(route('operations.disposal-methods'));
        $unusedMethod = DisposalMethod::query()->where('name', 'Vendor Buyback')->firstOrFail();
        $this->actingAs($admin)->patch(route('operations.disposal-methods.toggle', $unusedMethod))
            ->assertRedirect(route('operations.disposal-methods'));
        $this->assertFalse($unusedMethod->fresh()->is_active);

        $asset2 = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-9101',
            'name' => 'Second Printer',
            'status' => 'available',
            'condition' => 'damaged',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        $this->actingAs($admin)->post(route('operations.disposals.store'), [
            'asset_id' => $asset2->id,
            'disposal_method_id' => $unusedMethod->id,
            'disposed_at' => now()->toDateString(),
            'reason' => 'Should fail',
            'confirm' => '1',
        ])->assertSessionHasErrors('disposal_method_id');
    }

    public function test_admin_asset_transfer_notifies_both_previous_and_new_employees(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $fromUser = $this->makeUser(User::ROLE_EMPLOYEE, ['name' => 'From Staff', 'email' => 'from.staff@gmail.com']);
        $toUser = $this->makeUser(User::ROLE_EMPLOYEE, ['name' => 'To Staff', 'email' => 'to.staff@gmail.com']);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-9200',
            'name' => 'Dell XPS 13',
            'status' => 'available',
            'condition' => 'good',
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);

        $today = now()->toDateString();
        $this->actingAs($admin)->post(route('operations.assignments.store'), [
            'asset_id' => $asset->id,
            'assignment_type' => 'employee',
            'employee_id' => $fromUser->employee->id,
            'assigned_at' => $today,
        ])->assertRedirect();

        $fromUser->notifications()->delete();
        $toUser->notifications()->delete();

        $this->actingAs($admin)->post(route('operations.transfers.store'), [
            'asset_id' => $asset->id,
            'to_employee_id' => $toUser->employee->id,
            'transferred_at' => $today,
            'reason' => 'Team reassignment',
        ])->assertRedirect();

        $this->assertSame(1, $fromUser->notifications()->where('data->kind', 'asset_transfer')->count());
        $this->assertStringContainsString('transferred from you', $fromUser->notifications()->first()->data['message']);
        $this->assertSame(1, $toUser->notifications()->where('data->kind', 'asset_transfer')->count());
        $this->assertStringContainsString('transferred to you', $toUser->notifications()->first()->data['message']);
    }

    public function test_job_title_master_data_is_separated_from_user_role_permission(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $employeeRole = Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee']);
        $department = Department::query()->create(['code' => 'ENG', 'name' => 'Engineering', 'is_active' => true]);

        $this->actingAs($admin)->post(route('admin.job-titles.store'), [
            'name' => 'Senior Developer',
            'description' => 'Backend and frontend engineering',
        ])->assertRedirect(route('admin.job-titles'));

        $jobTitle = JobTitle::query()->where('name', 'Senior Developer')->firstOrFail();

        $this->actingAs($admin)->post(route('admin.users.store'), [
            'name' => 'Khin Maung',
            'email' => 'khin.maung@gmail.com',
            'role_id' => $employeeRole->id,
            'job_title_id' => $jobTitle->id,
            'department_id' => $department->id,
            'password' => 'StrongPass#123',
            'password_confirmation' => 'StrongPass#123',
        ])->assertRedirect(route('admin.users'));

        $created = User::query()->where('email', 'khin.maung@gmail.com')->with(['role', 'employee.jobTitle'])->firstOrFail();
        $this->assertSame(User::ROLE_EMPLOYEE, $created->role->slug);
        $this->assertSame($jobTitle->id, $created->employee->job_title_id);
        $this->assertSame('Senior Developer', $created->employee->job_title_label);

        $this->actingAs($admin)->get(route('admin.users', ['job_title_id' => $jobTitle->id]))
            ->assertOk()
            ->assertSeeText('Khin Maung')
            ->assertSeeText('Senior Developer');
    }

    public function test_maintenance_workflow_skips_it_technician_assignment_and_admin_restores_status_directly(): void
    {
        $admin = $this->makeUser(User::ROLE_ADMIN);
        $employeeUser = $this->makeUser(User::ROLE_EMPLOYEE, ['name' => 'Su Su', 'email' => 'su.su@gmail.com']);
        $category = Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        $asset = Asset::query()->create([
            'category_id' => $category->id,
            'asset_code' => 'AST-9300',
            'name' => 'MacBook Air',
            'status' => 'assigned',
            'condition' => 'good',
            'current_employee_id' => $employeeUser->employee->id,
            'created_by' => $admin->id,
            'updated_by' => $admin->id,
        ]);
        AssetAssignment::query()->create([
            'asset_id' => $asset->id,
            'assignment_type' => 'employee',
            'employee_id' => $employeeUser->employee->id,
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now()->subDay(),
        ]);

        // 1. Employee submits maintenance report.
        $this->actingAs($employeeUser)->post(route('employee.maintenance.report'), [
            'asset_id' => $asset->id,
            'description' => 'Keyboard keys stopped responding properly.',
            'problem_type' => 'hardware',
        ])->assertRedirect(route('operations.my-maintenance'));

        $record = MaintenanceRecord::query()->where('asset_id', $asset->id)->firstOrFail();
        $this->assertSame('reported', $record->status);

        // 2. Admin approves directly into in_progress (no IT Technician assignment step).
        $this->actingAs($admin)->put(route('operations.maintenance.approve', $record))
            ->assertRedirect(route('operations.maintenance'));

        $record->refresh();
        $asset->refresh();
        $this->assertSame('in_progress', $record->status);
        $this->assertNull($record->assigned_to_user_id);
        $this->assertSame('under_maintenance', $asset->condition);

        // Maintenance page shows complete action instead of Assign to IT.
        $this->actingAs($admin)->get(route('operations.maintenance'))
            ->assertOk()
            ->assertDontSee('Assign to IT')
            ->assertSee('Complete maintenance');

        // 3. Admin completes maintenance and sets status back to Available & Good.
        $this->actingAs($admin)->put(route('operations.maintenance.complete', $record), [
            'final_condition' => 'good',
            'asset_status' => 'available',
            'cost' => '45.00',
            'repair_description' => 'Replaced keyboard assembly.',
            'handover_remarks' => 'Ready for reuse.',
        ])->assertRedirect(route('operations.maintenance'));

        $record->refresh();
        $asset->refresh();
        $this->assertSame('completed', $record->status);
        $this->assertSame('repaired', $record->outcome);
        $this->assertSame('available', $asset->status);
        $this->assertSame('good', $asset->condition);
        $this->assertNull($asset->current_employee_id);
        $this->assertGreaterThan(0, $employeeUser->notifications()->where('data->kind', 'maintenance_completed')->count());
    }

    public function test_excel_and_csv_imports_validate_master_data_and_formats(): void
    {
        Mail::fake();
        Storage::fake('local');
        $admin = $this->makeUser(User::ROLE_ADMIN);
        Role::query()->firstOrCreate(['slug' => User::ROLE_EMPLOYEE], ['name' => 'Employee']);
        Category::query()->create(['code' => 'LAPTOP', 'name' => 'Laptop', 'is_active' => true]);
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment', 'is_active' => true]);
        Brand::query()->create(['name' => 'DeadBrand', 'normalized_name' => 'deadbrand', 'is_active' => false]);
        Supplier::query()->create(['name' => 'BlockedVendor', 'normalized_name' => 'blockedvendor', 'is_active' => false]);
        JobTitle::query()->create(['name' => 'Accountant', 'normalized_name' => 'accountant', 'is_active' => true]);

        // Employee CSV with invalid employee_code, digits-only name, and unknown job_title is rejected.
        $empCsv = implode("\n", [
            'employee_code,first_name,last_name,email,phone,department,job_title,role',
            '!,12345,67890,bad@gmail.com,,,UnknownTitle,invalid_role',
        ]);
        $this->actingAs($admin)->post(route('admin.users.import'), [
            'employee_file' => UploadedFile::fake()->createWithContent('employees.csv', $empCsv),
        ])->assertRedirect(route('admin.users'));
        $failures = session('import_failures', []);
        $joined = implode(' ', $failures);
        $this->assertStringContainsString('Employee code', $joined);
        $this->assertStringContainsString('First name', $joined);
        $this->assertStringContainsString('Job Titles', $joined);
        $this->assertStringContainsString('Roles & permissions', $joined);

        // Purchase CSV rejects inactive supplier.
        $purchaseCsv = implode("\n", [
            'Item Name,Item,Brand,Model,Quantity,Unit Cost,Supplier,Purchase Order Reference,Received Date,Description',
            'Laptop,Laptop,,X1,1,1000.00,BlockedVendor,PO-1,'.today()->toDateString().',Test',
        ]);
        $previewResp = $this->actingAs($admin)->post(route('operations.purchases.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('purchases.csv', $purchaseCsv),
        ])->assertRedirect();
        $this->get($previewResp->headers->get('Location'))
            ->assertOk()
            ->assertSeeText("Supplier 'BlockedVendor' is inactive in Supplier Management.");

        // Consumable CSV rejects inactive supplier.
        $consRows = [
            ConsumableCsvImport::HEADERS,
            ['A4 Copy Paper', 'Office Equipment', '', '', 'ream', '2', '5', '10.00', '', 'BlockedVendor', 'PO-2', today()->toDateString()],
        ];
        $stream = fopen('php://temp', 'w+');
        foreach ($consRows as $r) {
            fputcsv($stream, $r, ',', '"', '');
        }
        rewind($stream);
        $consCsv = stream_get_contents($stream);
        fclose($stream);
        $consPreview = $this->actingAs($admin)->post(route('operations.consumables.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('consumables.csv', $consCsv),
        ])->assertRedirect();
        $this->get($consPreview->headers->get('Location'))
            ->assertOk()
            ->assertSeeText("Supplier 'BlockedVendor' is inactive in Supplier Management.");

        // Asset CSV rejects future purchase date and inactive brand.
        $assetCsv = implode("\n", [
            'Asset,Asset code,Item,Serial number,Location,Purchase Date,Purchase Cost,Condition,Status,Brand,Model',
            'Laptop,AST-FUT1,Laptop,SN-FUT1,,'.today()->addDays(2)->toDateString().',500.00,good,available,DeadBrand,X1',
        ]);
        $this->actingAs($admin)->post(route('admin.assets.import'), [
            'csv_file' => UploadedFile::fake()->createWithContent('assets.csv', $assetCsv),
        ])->assertSessionHasErrors('csv_file', null, 'import');
    }
}
