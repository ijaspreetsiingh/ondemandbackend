<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasColumn('bookings', 'invoice_provider_issued')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->boolean('invoice_provider_issued')->nullable();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('bookings', 'invoice_provider_issued')) {
            Schema::table('bookings', function (Blueprint $table) {
                $table->dropColumn('invoice_provider_issued');
            });
        }
    }
};
