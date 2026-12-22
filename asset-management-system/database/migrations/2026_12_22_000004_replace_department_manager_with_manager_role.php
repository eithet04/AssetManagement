<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $hasDescription = Schema::hasColumn('roles', 'description');
        $roleDetails = ['name' => 'Manager', 'updated_at' => now()];
        if ($hasDescription) {
            $roleDetails['description'] = 'Monitor department assets and review department requests and reports.';
        }

        $managerRole = DB::table('roles')->where('slug', 'manager')->first();
        $departmentManagerRole = DB::table('roles')->where('slug', 'department_manager')->first();

        if ($managerRole && $departmentManagerRole) {
            DB::table('users')
                ->where('role_id', $departmentManagerRole->id)
                ->update(['role_id' => $managerRole->id]);

            DB::table('roles')
                ->where('id', $managerRole->id)
                ->update($roleDetails);

            DB::table('roles')
                ->where('id', $departmentManagerRole->id)
                ->delete();
        } elseif ($departmentManagerRole) {
            DB::table('roles')
                ->where('id', $departmentManagerRole->id)
                ->update(['slug' => 'manager', ...$roleDetails]);
        } elseif (! $managerRole) {
            DB::table('roles')->insert([
                'slug' => 'manager',
                ...$roleDetails,
                'created_at' => now(),
            ]);
        }

        if (Schema::hasTable('audit_logs')) {
            DB::table('audit_logs')
                ->where('actor_role', 'department_manager')
                ->update(['actor_role' => 'manager']);
        }
    }

    public function down(): void
    {
        // One-way role consolidation: Department Manager has been merged into Manager.
    }
};
