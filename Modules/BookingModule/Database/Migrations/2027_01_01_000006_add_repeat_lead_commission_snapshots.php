<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('booking_repeats', function (Blueprint $table) {
            $table->decimal('lead_admin_commission_percent', 5, 2)->nullable();
            $table->decimal('lead_admin_commission_amount', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('booking_repeats', function (Blueprint $table) {
            $table->dropColumn(['lead_admin_commission_percent', 'lead_admin_commission_amount']);
        });
    }
};
