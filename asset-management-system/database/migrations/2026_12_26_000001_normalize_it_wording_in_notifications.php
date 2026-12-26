<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notifications')) {
            return;
        }

        $replacements = [
            'returned by IT' => 'returned by Maintenance Technician',
            'IT completed maintenance' => 'Maintenance Technician completed maintenance',
            'assigned to IT' => 'assigned to Maintenance Technician',
            'sent to IT' => 'sent to Maintenance Technician',
            'IT Staff / Technician' => 'Maintenance Technician',
            'IT Technician' => 'Maintenance Technician',
        ];

        DB::table('notifications')->orderBy('id')->chunk(200, function ($rows) use ($replacements): void {
            foreach ($rows as $row) {
                $updated = str_replace(array_keys($replacements), array_values($replacements), (string) $row->data);
                if ($updated !== (string) $row->data) {
                    DB::table('notifications')->where('id', $row->id)->update(['data' => $updated]);
                }
            }
        });
    }

    public function down(): void
    {
        // Intentional one-way wording normalization.
    }
};
