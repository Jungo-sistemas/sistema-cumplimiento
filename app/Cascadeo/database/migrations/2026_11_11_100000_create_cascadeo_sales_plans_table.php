<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Plan de venta (litros) de cada zona por mes, tal como está en la Plataforma KPI
 * (kpi_monthly_plans): total, por segmento (ATQ, EC, muelles) y contado. El crédito de cada
 * segmento es segmento − contado del segmento. Se guarda por zone_key ("06-01") para tener las
 * 23 zonas aunque no se midan. Lo carga cascadeo:plan; con él se reparte el plan entre los
 * supervisores (SalesPlan).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_sales_plans', function (Blueprint $table) {
            $table->id();
            $table->string('zone_key', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('total', 14, 2)->nullable();
            $table->decimal('atq', 14, 2)->nullable();
            $table->decimal('ec', 14, 2)->nullable();
            $table->decimal('muelles', 14, 2)->nullable();
            $table->decimal('contado', 14, 2)->nullable();
            $table->decimal('contado_atq', 14, 2)->nullable();
            $table->decimal('contado_ec', 14, 2)->nullable();
            $table->decimal('contado_muelles', 14, 2)->nullable();
            $table->decimal('credito', 14, 2)->nullable();
            $table->foreignId('import_run_id')->nullable()->constrained('cascadeo_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['zone_key', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_sales_plans');
    }
};
