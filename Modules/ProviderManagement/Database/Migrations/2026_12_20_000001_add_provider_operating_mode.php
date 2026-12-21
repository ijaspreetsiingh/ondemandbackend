<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('providers', function (Blueprint $table) {
            if (!Schema::hasColumn('providers', 'operating_mode')) {
                $table->string('operating_mode', 20)->default('provider')->after('independent_mode');
            }
            if (!Schema::hasColumn('providers', 'serviceman_commission_percent')) {
                $table->decimal('serviceman_commission_percent', 8, 4)->default(0)->after('provider_commission_percent');
            }
            if (!Schema::hasColumn('providers', 'manager_monthly_salary')) {
                $table->decimal('manager_monthly_salary', 24, 2)->default(0)->after('serviceman_commission_percent');
            }
        });

        if (!Schema::hasTable('manager_salary_payments')) {
            Schema::create('manager_salary_payments', function (Blueprint $table) {
                $table->char('id', 36)->primary();
                $table->char('provider_id', 36)->index();
                $table->char('paid_by', 36)->nullable();
                $table->date('salary_month');
                $table->decimal('amount', 24, 2);
                $table->string('reference_note', 255)->nullable();
                $table->timestamps();
                $table->unique(['provider_id', 'salary_month'], 'manager_salary_provider_month_unique');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('manager_salary_payments');
        Schema::table('providers', function (Blueprint $table) {
            $columns = [];
            if (Schema::hasColumn('providers', 'serviceman_commission_percent')) {
                $columns[] = 'serviceman_commission_percent';
            }
            if (Schema::hasColumn('providers', 'operating_mode')) {
                $columns[] = 'operating_mode';
            }
            if (Schema::hasColumn('providers', 'manager_monthly_salary')) {
                $columns[] = 'manager_monthly_salary';
            }
            if ($columns) {
                $table->dropColumn($columns);
            }
        });
    }
};
