<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('items') && ! Schema::hasColumn('items', 'requires_maintenance')) {
            Schema::table('items', function (Blueprint $table): void {
                $table->boolean('requires_maintenance')->default(true)->after('is_active');
            });
        }

        if (Schema::hasTable('roles')) {
            DB::table('roles')
                ->where('slug', 'it_technician')
                ->update(['name' => 'Maintenance Technician', 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('items') && Schema::hasColumn('items', 'requires_maintenance')) {
            Schema::table('items', function (Blueprint $table): void {
                $table->dropColumn('requires_maintenance');
            });
        }

        if (Schema::hasTable('roles')) {
            DB::table('roles')
                ->where('slug', 'it_technician')
                ->update(['name' => 'IT Staff / Technician', 'updated_at' => now()]);
        }
    }
};
