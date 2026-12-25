<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Restores a real database export into an otherwise empty, migrated database. */
class BusinessSnapshotSeeder extends Seeder
{
    public const TABLES = [
        'roles', 'users', 'departments', 'locations', 'items', 'brands',
        'catalog_items', 'employees', 'company_settings', 'purchase_masters',
        'asset_purchase_records', 'assets', 'asset_assignments', 'asset_returns',
        'asset_return_requests', 'asset_requests', 'asset_request_histories',
        'maintenance_records', 'maintenance_histories', 'asset_verification_sessions',
        'asset_verification_items', 'asset_disposals', 'asset_replacement_reviews',
        'consumable_items', 'consumable_transactions', 'asset_status_histories',
        'asset_activities', 'audit_logs',
        'notifications',
    ];

    public function run(): void
    {
        $path = database_path('seeders/business-snapshot.json');
        if (! is_file($path)) {
            throw new RuntimeException('Export the current database first with php artisan business:export-seed-data.');
        }
        $snapshot = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        if (($snapshot['version'] ?? null) !== 1 || array_keys($snapshot['tables'] ?? []) !== self::TABLES) {
            throw new RuntimeException('The business snapshot does not match the current seeder table list.');
        }
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table)) {
                throw new RuntimeException("Missing migrated table: {$table}.");
            }
            if ($table === 'roles') {
                $snapshotSlugs = array_column($snapshot['tables']['roles'], 'slug');
                $existingSlugs = DB::table('roles')->pluck('slug')->all();
                if (array_diff($existingSlugs, $snapshotSlugs) !== []) {
                    throw new RuntimeException('The database contains roles that are absent from the snapshot.');
                }

                continue;
            }
            if (DB::table($table)->exists()) {
                throw new RuntimeException("{$table} already contains data. Restore the snapshot only into an empty, migrated database.");
            }
        }

        DB::transaction(function () use ($snapshot): void {
            // Migrations install standard roles before any users exist.
            DB::table('roles')->delete();
            foreach (self::TABLES as $table) {
                $rows = $snapshot['tables'][$table];
                if (! is_array($rows)) {
                    throw new RuntimeException("Invalid rows for {$table}.");
                }
                $columns = array_flip(Schema::getColumnListing($table));
                $rows = array_map(function (array $row) use ($columns, $table): array {
                    foreach (array_diff_key($row, $columns) as $column => $value) {
                        if ($value !== null) {
                            throw new RuntimeException("Snapshot column {$table}.{$column} is missing from the migrated schema and has data.");
                        }
                    }

                    return array_intersect_key($row, $columns);
                }, $rows);
                foreach (array_chunk($this->parentsFirst($rows, $table), 100) as $chunk) {
                    DB::table($table)->insert($chunk);
                }
                if (DB::getDriverName() === 'pgsql' && $table !== 'notifications' && $rows !== []) {
                    $sequence = DB::selectOne('select pg_get_serial_sequence(?, ?) as name', [$table, 'id'])?->name;
                    if ($sequence) {
                        DB::statement('select setval(?::regclass, ?, true)', [$sequence, max(array_column($rows, 'id'))]);
                    }
                }
            }
        });
    }

    /** Self-referencing rows must be inserted after their parents. */
    private function parentsFirst(array $rows, string $table): array
    {
        $parentColumn = match ($table) {
            'locations', 'items' => 'parent_id',
            'asset_assignments' => 'previous_assignment_id',
            default => null,
        };
        if (! $parentColumn) {
            return $rows;
        }

        $byId = array_column($rows, null, 'id');
        $ordered = [];
        $visit = function (int $id) use (&$visit, &$ordered, $byId, $parentColumn): void {
            if (isset($ordered[$id])) {
                return;
            }
            $row = $byId[$id];
            $parentId = $row[$parentColumn] ?? null;
            if ($parentId !== null && isset($byId[$parentId])) {
                $visit((int) $parentId);
            }
            $ordered[$id] = $row;
        };
        foreach (array_keys($byId) as $id) {
            $visit((int) $id);
        }

        return array_values($ordered);
    }
}
