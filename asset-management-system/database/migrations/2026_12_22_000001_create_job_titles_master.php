<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('job_titles', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('normalized_name')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        Schema::table('employees', function (Blueprint $table): void {
            $table->foreignId('job_title_id')->nullable()->after('department_id')->constrained('job_titles')->nullOnDelete();
        });

        $titleIds = [];
        DB::table('employees')->select('id', 'job_title')->orderBy('id')->chunk(500, function ($rows) use (&$titleIds): void {
            foreach ($rows as $row) {
                $name = trim(preg_replace('/\s+/u', ' ', (string) $row->job_title));
                $normalizedName = mb_strtolower($name);
                if ($normalizedName === '') {
                    continue;
                }
                if (! isset($titleIds[$normalizedName])) {
                    $titleIds[$normalizedName] = DB::table('job_titles')->insertGetId([
                        'name' => $name,
                        'normalized_name' => $normalizedName,
                        'is_active' => true,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
                DB::table('employees')->where('id', $row->id)->update([
                    'job_title_id' => $titleIds[$normalizedName],
                    'job_title' => $name,
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('job_title_id');
        });

        Schema::dropIfExists('job_titles');
    }
};
