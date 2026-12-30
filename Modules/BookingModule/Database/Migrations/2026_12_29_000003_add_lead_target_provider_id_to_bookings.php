<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('bookings', 'lead_target_provider_id')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->unsignedBigInteger('lead_target_provider_id')->nullable()->after('is_zone_lead');
                $table->index('lead_target_provider_id', 'bookings_lead_target_provider_idx');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'lead_target_provider_id')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropIndex('bookings_lead_target_provider_idx');
                $table->dropColumn('lead_target_provider_id');
            });
        }
    }
};
