<?php

namespace Tests\Feature;

use Database\Seeders\BusinessSnapshotSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class BusinessSnapshotSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_snapshot_restores_all_business_tables_into_an_empty_database(): void
    {
        $path = database_path('seeders/business-snapshot.json');
        if (! is_file($path)) {
            $this->markTestSkipped('The private business snapshot has not been exported.');
        }

        $snapshot = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $snapshotSlugs = array_column($snapshot['tables']['roles'] ?? [], 'slug');
        $existingSlugs = DB::table('roles')->pluck('slug')->all();
        if (($snapshot['version'] ?? null) !== 1
            || array_keys($snapshot['tables'] ?? []) !== BusinessSnapshotSeeder::TABLES
            || array_diff($existingSlugs, $snapshotSlugs) !== []
            || collect(BusinessSnapshotSeeder::TABLES)->contains(fn (string $table) => ! Schema::hasTable($table))) {
            $this->markTestSkipped('The private business snapshot predates the current database schema.');
        }
        $this->seed(BusinessSnapshotSeeder::class);

        foreach (BusinessSnapshotSeeder::TABLES as $table) {
            $this->assertSame(count($snapshot['tables'][$table]), DB::table($table)->count(), $table);
        }
        $sourceUser = $snapshot['tables']['users'][0];
        $restoredUser = DB::table('users')->find($sourceUser['id']);
        $this->assertSame($sourceUser['name'], $restoredUser->name);
        $this->assertSame($sourceUser['email'], $restoredUser->email);
        $this->assertSame($sourceUser['password'], $restoredUser->password);
        $this->assertSame(0, DB::table('asset_assignments')
            ->whereNull('employee_id')->whereNull('location_id')->count());

        $this->expectException(RuntimeException::class);
        $this->seed(BusinessSnapshotSeeder::class);
    }
}
