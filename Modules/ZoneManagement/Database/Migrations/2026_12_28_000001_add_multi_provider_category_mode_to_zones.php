<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            if (!Schema::hasColumn('zones', 'allow_multiple_providers_per_category')) {
                $table->boolean('allow_multiple_providers_per_category')->default(false)->after('max_search_radius');
            }
        });
    }

    public function down(): void
    {
        Schema::table('zones', function (Blueprint $table) {
            if (Schema::hasColumn('zones', 'allow_multiple_providers_per_category')) {
                $table->dropColumn('allow_multiple_providers_per_category');
            }
        });
    }
};
