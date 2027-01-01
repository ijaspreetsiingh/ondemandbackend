<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('zone_provider_lead_plans', function (Blueprint $table) {
            $table->string('billing_mode', 20)->default('fixed')->after('price');
            $table->decimal('commission_percent', 5, 2)->nullable()->after('billing_mode');
        });

        Schema::create('zone_provider_lead_plan_payments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('provider_id');
            $table->uuid('zone_id');
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('amount', 14, 2);
            $table->uuid('collected_by')->nullable();
            $table->string('note', 500)->nullable();
            $table->timestamps();
            $table->index(['provider_id', 'zone_id', 'period_start', 'period_end'], 'zone_lead_plan_payments_provider_zone_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_provider_lead_plan_payments');
        Schema::table('zone_provider_lead_plans', function (Blueprint $table) {
            $table->dropColumn(['billing_mode', 'commission_percent']);
        });
    }
};
