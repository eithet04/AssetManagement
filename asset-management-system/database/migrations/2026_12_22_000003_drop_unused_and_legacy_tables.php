<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('asset_replacement_reviews');
        Schema::dropIfExists('asset_reservations');
        Schema::dropIfExists('asset_return_requests');
    }

    public function down(): void
    {
        // Intentionally left empty: these legacy tables were removed permanently.
    }
};
