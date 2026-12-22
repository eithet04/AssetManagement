<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disposal_methods', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('normalized_name')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        $defaults = [
            ['code' => 'sale', 'name' => 'Sale', 'description' => 'Sold to an external buyer or employee.'],
            ['code' => 'donation', 'name' => 'Donation', 'description' => 'Donated to a charity, school, or community organization.'],
            ['code' => 'recycling', 'name' => 'Recycling', 'description' => 'Sent to certified e-waste or material recycling.'],
            ['code' => 'destruction', 'name' => 'Destruction', 'description' => 'Permanently destroyed or scrapped beyond recovery.'],
            ['code' => 'other', 'name' => 'Other', 'description' => 'Other approved disposal method.'],
        ];

        $methodIds = [];
        foreach ($defaults as $method) {
            $id = DB::table('disposal_methods')->insertGetId([
                'name' => $method['name'],
                'code' => $method['code'],
                'normalized_name' => mb_strtolower($method['name']),
                'description' => $method['description'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $methodIds[$method['code']] = $id;
            $methodIds[mb_strtolower($method['name'])] = $id;
        }

        Schema::table('asset_disposals', function (Blueprint $table): void {
            $table->foreignId('disposal_method_id')->nullable()->after('method')->constrained('disposal_methods')->nullOnDelete();
        });

        DB::table('asset_disposals')->select('id', 'method')->orderBy('id')->chunk(500, function ($rows) use (&$methodIds): void {
            foreach ($rows as $row) {
                $raw = trim((string) $row->method);
                if ($raw === '') {
                    continue;
                }
                $key = mb_strtolower($raw);
                if (! isset($methodIds[$key])) {
                    $code = Str::slug($raw, '_');
                    if ($code === '') {
                        $code = 'method_'.$row->id;
                    }
                    $name = ucfirst($raw);
                    $id = DB::table('disposal_methods')->insertGetId([
                        'name' => $name,
                        'code' => $code,
                        'normalized_name' => mb_strtolower($name),
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                    $methodIds[$key] = $id;
                    $methodIds[$code] = $id;
                }
                DB::table('asset_disposals')->where('id', $row->id)->update([
                    'disposal_method_id' => $methodIds[$key],
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('asset_disposals', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('disposal_method_id');
        });

        Schema::dropIfExists('disposal_methods');
    }
};
