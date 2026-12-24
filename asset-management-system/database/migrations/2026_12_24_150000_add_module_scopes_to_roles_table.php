<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('roles', 'module_scopes')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->json('module_scopes')->nullable()->after('data_scope');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('roles', 'module_scopes')) {
            Schema::table('roles', function (Blueprint $table): void {
                $table->dropColumn('module_scopes');
            });
        }
    }
};
