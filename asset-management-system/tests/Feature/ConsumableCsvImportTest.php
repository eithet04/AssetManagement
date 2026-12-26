<?php

namespace Tests\Feature;

use App\Actions\Consumables\ConsumableCsvImport;
use App\Models\Category;
use App\Models\ConsumableItem;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ConsumableCsvImportTest extends TestCase
{
    use RefreshDatabase;

    public function test_valid_csv_previews_then_creates_items_and_opening_stock_history(): void
    {
        Storage::fake('local');
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment', 'is_active' => true]);
        $admin = $this->user(User::ROLE_ADMIN);
        $csv = $this->csv([
            ['USB mouse', 'Office Equipment', '', 'Wired mouse', 'piece', '3', '12', '8.50', '', 'Sample Vendor', 'PO-100', today()->toDateString()],
            ['HDMI cable', 'Office Equipment', '', '', 'piece', '5', '0', '', '', '', '', ''],
        ]);
        $response = $this->actingAs($admin)->post(route('operations.consumables.import.preview'), [
            'csv_file' => UploadedFile::fake()->createWithContent('consumables.csv', $csv),
        ])->assertRedirect();
        $url = $response->headers->get('Location');
        $this->assertSame(0, ConsumableItem::query()->count());
        $this->get($url)->assertOk()->assertSeeText('USB mouse')->assertSeeText('✓ Valid')->assertSeeText('Import 2 valid rows');
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->post(route('operations.consumables.import.confirm'), ['token' => $query['token']])->assertRedirect(route('operations.consumables.index'));
        $this->assertSame(2, ConsumableItem::query()->count());
        $mouse = ConsumableItem::query()->where('name', 'USB mouse')->firstOrFail();
        $this->assertSame(12, $mouse->current_stock);
        $this->assertDatabaseHas('consumable_transactions', ['consumable_item_id' => $mouse->id, 'type' => 'in', 'previous_stock' => 0, 'new_stock' => 12, 'supplier' => 'Sample Vendor']);
        $this->assertSame(0, ConsumableItem::query()->where('name', 'HDMI cable')->firstOrFail()->transactions()->count());
        $this->post(route('operations.consumables.import.confirm'), ['token' => $query['token']])->assertNotFound();
    }

    public function test_invalid_rows_block_entire_import_and_finance_cannot_upload(): void
    {
        Storage::fake('local');
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment', 'is_active' => true]);
        $csv = $this->csv([
            ['Keyboard', 'Office Equipment', '', '', 'piece', '2', '1', '10.00', '', 'Vendor', 'PO-1', today()->toDateString()],
            ['Ink', 'Unknown item', '', '', 'piece', '2', '1', '10.00', '', 'Vendor', 'PO-2', today()->toDateString()],
        ]);
        $this->actingAs($this->user(User::ROLE_FINANCE_OFFICER))
            ->post(route('operations.consumables.import.preview'), ['csv_file' => UploadedFile::fake()->createWithContent('items.csv', $csv)])
            ->assertForbidden();
        $response = $this->actingAs($this->user(User::ROLE_ASSET_CONTROLLER))
            ->post(route('operations.consumables.import.preview'), ['csv_file' => UploadedFile::fake()->createWithContent('items.csv', $csv)])
            ->assertRedirect();
        $url = $response->headers->get('Location');
        $this->get($url)->assertOk()->assertSeeText("Item Type 'Unknown item' was not found. Add it in Items first");
        parse_str(parse_url($url, PHP_URL_QUERY), $query);
        $this->post(route('operations.consumables.import.confirm'), ['token' => $query['token']])->assertSessionHasErrors('csv_file');
        $this->assertSame(0, ConsumableItem::query()->count());
    }

    public function test_duplicate_names_and_incomplete_opening_stock_are_rejected(): void
    {
        Storage::fake('local');
        Category::query()->create(['code' => 'OFFICE', 'name' => 'Office Equipment', 'is_active' => true]);
        $csv = $this->csv([
            ['USB mouse', 'Office Equipment', '', '', 'piece', '2', '1', '', '', '', '', ''],
            [' usb  MOUSE ', 'Office Equipment', '', '', 'piece', '2', '0', '', '', '', '', ''],
        ]);
        $response = $this->actingAs($this->user(User::ROLE_ADMIN))
            ->post(route('operations.consumables.import.preview'), [
                'csv_file' => UploadedFile::fake()->createWithContent('items.csv', $csv),
            ])->assertRedirect();
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertSeeText('Unit Cost is required when Opening Quantity is greater than 0.')
            ->assertSeeText('Supplier is required when Opening Quantity is greater than 0.')
            ->assertSeeText("Consumable 'usb MOUSE' duplicates Row 2 in this file.");
        $this->assertSame(0, ConsumableItem::query()->count());
    }

    private function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        fputcsv($stream, ConsumableCsvImport::HEADERS, ',', '"', '');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ',', '"', '');
        }
        rewind($stream);
        $content = stream_get_contents($stream);
        fclose($stream);

        return $content;
    }

    private function user(string $slug): User
    {
        $role = Role::query()->firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);

        return User::factory()->create(['role_id' => $role->id, 'is_active' => true]);
    }
}
