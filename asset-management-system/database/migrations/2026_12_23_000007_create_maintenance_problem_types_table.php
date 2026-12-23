<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('maintenance_problem_types')) {
            Schema::create('maintenance_problem_types', function (Blueprint $table): void {
                $table->id();
                $table->string('code', 100)->unique();
                $table->string('name', 255);
                $table->string('normalized_name', 255)->unique();
                $table->text('description')->nullable();
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        $now = now();
        $defaults = [
            ['code' => 'hardware', 'name' => 'Hardware', 'description' => 'Physical component, mechanical, or electrical faults.'],
            ['code' => 'software', 'name' => 'Software', 'description' => 'Operating system, firmware, or application issues.'],
            ['code' => 'network', 'name' => 'Network', 'description' => 'Connectivity, Wi-Fi, or signal issues.'],
            ['code' => 'physical_damage', 'name' => 'Physical damage', 'description' => 'Cracked, broken, liquid-damaged, or worn parts.'],
            ['code' => 'other', 'name' => 'Other', 'description' => 'General maintenance or inspection requests.'],
        ];

        foreach ($defaults as $item) {
            $normalized = mb_strtolower($item['name']);
            $exists = DB::table('maintenance_problem_types')
                ->where('code', $item['code'])
                ->orWhere('normalized_name', $normalized)
                ->exists();

            if (! $exists) {
                DB::table('maintenance_problem_types')->insert([
                    'code' => $item['code'],
                    'name' => $item['name'],
                    'normalized_name' => $normalized,
                    'description' => $item['description'],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('maintenance_problem_types');
    }
};
