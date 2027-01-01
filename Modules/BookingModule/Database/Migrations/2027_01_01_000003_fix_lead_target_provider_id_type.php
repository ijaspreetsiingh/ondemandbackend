<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('bookings', function (Blueprint $table) {
            $table->string('lead_target_provider_id', 36)->nullable()->change();
        });
    }

    public function down(): void
    {
        // UUID values cannot be safely converted back to integers.
    }
};
