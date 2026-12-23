<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('job_titles') || ! Schema::hasTable('roles')) {
            return;
        }

        $roleNames = DB::table('roles')
            ->pluck('name')
            ->map(fn (string $name): string => mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? '')))
            ->filter()
            ->unique()
            ->values()
            ->all();

        $legacyRoleTitleIds = DB::table('job_titles')
            ->whereIn('normalized_name', $roleNames)
            ->pluck('id')
            ->all();

        if ($legacyRoleTitleIds !== []) {
            DB::table('employees')
                ->whereIn('job_title_id', $legacyRoleTitleIds)
                ->update([
                    'job_title_id' => null,
                    'job_title' => null,
                ]);

            DB::table('job_titles')
                ->whereIn('id', $legacyRoleTitleIds)
                ->delete();
        }

        // Also clear any orphaned legacy employees.job_title strings that exactly match a role name.
        if (Schema::hasColumn('employees', 'job_title') && $roleNames !== []) {
            DB::table('employees')
                ->whereNull('job_title_id')
                ->whereNotNull('job_title')
                ->get(['id', 'job_title'])
                ->each(function (object $employee) use ($roleNames): void {
                    $normalized = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $employee->job_title) ?? ''));
                    if (in_array($normalized, $roleNames, true)) {
                        DB::table('employees')->where('id', $employee->id)->update(['job_title' => null]);
                    }
                });
        }
    }

    public function down(): void
    {
        // One-way cleanup: role names should not be stored as HR job titles.
    }
};
