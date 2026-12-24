<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('disposal_reasons', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('code')->unique();
            $table->string('normalized_name')->unique();
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamps();
        });

        $defaults = [
            [
                'code' => 'damaged_beyond_repair',
                'name' => 'Damaged Beyond Repair',
                'description' => 'Repair is not feasible or exceeds asset replacement value.',
            ],
            [
                'code' => 'end_of_life',
                'name' => 'End of Life',
                'description' => 'Asset has reached the end of its useful operating lifespan.',
            ],
            [
                'code' => 'obsolete',
                'name' => 'Obsolete / Outdated',
                'description' => 'Equipment or technology is no longer supported or compatible.',
            ],
            [
                'code' => 'upgraded_replaced',
                'name' => 'Upgraded / Replaced',
                'description' => 'Replaced with newer or higher-capacity equipment.',
            ],
            [
                'code' => 'lost_or_stolen',
                'name' => 'Lost or Stolen',
                'description' => 'Asset is confirmed missing, lost, or stolen.',
            ],
            [
                'code' => 'surplus',
                'name' => 'Surplus / No Longer Needed',
                'description' => 'Asset is no longer required for business operations.',
            ],
            [
                'code' => 'other',
                'name' => 'Other',
                'description' => 'Other approved disposal reason.',
            ],
        ];

        $reasonIds = [];
        foreach ($defaults as $reason) {
            $id = DB::table('disposal_reasons')->insertGetId([
                'name' => $reason['name'],
                'code' => $reason['code'],
                'normalized_name' => mb_strtolower($reason['name']),
                'description' => $reason['description'],
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $reasonIds[$reason['code']] = $id;
            $reasonIds[mb_strtolower($reason['name'])] = $id;
        }

        Schema::table('asset_disposals', function (Blueprint $table): void {
            $table->foreignId('disposal_reason_id')
                ->nullable()
                ->after('reason')
                ->constrained('disposal_reasons')
                ->nullOnDelete();
            $table->string('remarks', 300)->nullable()->after('disposal_reason_id');
        });

        // Match existing disposal records to seeded reasons when names/codes align,
        // preserving custom legacy text intact on unmatched records.
        DB::table('asset_disposals')->select('id', 'reason')->orderBy('id')->chunk(500, function ($rows) use ($reasonIds): void {
            foreach ($rows as $row) {
                $key = mb_strtolower(trim((string) $row->reason));
                if ($key !== '' && isset($reasonIds[$key])) {
                    DB::table('asset_disposals')->where('id', $row->id)->update([
                        'disposal_reason_id' => $reasonIds[$key],
                    ]);
                }
            }
        });
    }

    public function down(): void
    {
        Schema::table('asset_disposals', function (Blueprint $table): void {
            $table->dropColumn('remarks');
            $table->dropConstrainedForeignId('disposal_reason_id');
        });

        Schema::dropIfExists('disposal_reasons');
    }
};
