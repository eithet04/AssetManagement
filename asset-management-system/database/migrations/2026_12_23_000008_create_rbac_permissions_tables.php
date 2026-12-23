<?php

use App\Support\RbacCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table): void {
                if (! Schema::hasColumn('roles', 'data_scope')) {
                    $table->string('data_scope', 20)->default('all')->after('description');
                }
                if (! Schema::hasColumn('roles', 'is_system')) {
                    $table->boolean('is_system')->default(false)->after('data_scope');
                }
                if (! Schema::hasColumn('roles', 'home_route')) {
                    $table->string('home_route', 100)->nullable()->after('is_system');
                }
            });
        }

        if (! Schema::hasTable('permissions')) {
            Schema::create('permissions', function (Blueprint $table): void {
                $table->id();
                $table->string('slug', 80)->unique();
                $table->string('module', 60);
                $table->string('action', 40);
                $table->string('label', 120);
                $table->string('description', 255)->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();

                $table->index(['module', 'sort_order']);
            });
        }

        if (! Schema::hasTable('role_permissions')) {
            Schema::create('role_permissions', function (Blueprint $table): void {
                $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
                $table->foreignId('permission_id')->constrained('permissions')->cascadeOnDelete();

                $table->primary(['role_id', 'permission_id']);
            });
        }

        RbacCatalog::syncDefaults();
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');

        if (Schema::hasTable('roles')) {
            Schema::table('roles', function (Blueprint $table): void {
                $columns = array_values(array_filter(
                    ['home_route', 'is_system', 'data_scope'],
                    fn (string $column): bool => Schema::hasColumn('roles', $column),
                ));

                if ($columns !== []) {
                    $table->dropColumn($columns);
                }
            });
        }
    }
};
