<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('zone_provider_lead_plans', function (Blueprint $table) {
            $table->uuid('provider_id');
            $table->uuid('zone_id');
            $table->decimal('price', 14, 2);
            $table->unsignedTinyInteger('duration_months');
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedInteger('service_limit');
            $table->boolean('is_active')->default(false);
            $table->timestamps();
            $table->primary(['provider_id', 'zone_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zone_provider_lead_plans');
    }
};
