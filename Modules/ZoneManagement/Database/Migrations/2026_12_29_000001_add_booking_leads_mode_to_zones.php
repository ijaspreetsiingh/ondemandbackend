<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            if (!Schema::hasColumn('zones', 'booking_leads_enabled')) {
                $table->boolean('booking_leads_enabled')->default(false)->after('allow_multiple_providers_per_category');
            }
        });
    }

    public function down(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            if (Schema::hasColumn('zones', 'booking_leads_enabled')) {
                $table->dropColumn('booking_leads_enabled');
            }
        });
    }
};
