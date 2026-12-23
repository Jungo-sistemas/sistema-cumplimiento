<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resultado real de un KPI para un nodo, por corte semanal. Mismo contrato que el repo KPI:
 * el valor es ACUMULADO desde el día 1 del mes y "week" es el índice del corte (1-6), no la
 * semana ISO. El resultado del mes es el del último corte cargado.
 *
 * week = 0 → valor mensual sin corte (captura manual de KPIs que solo se miden al cierre).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->foreignId('kpi_definition_id')->constrained('cascadeo_kpi_definitions')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->unsignedTinyInteger('week');
            $table->decimal('value', 18, 4);
            // cubo (importación automática) · manual (captura / plantilla)
            $table->string('origin', 10)->default('cubo');
            $table->foreignId('captured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('import_run_id')->nullable()->constrained('cascadeo_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['org_node_id', 'kpi_definition_id', 'year', 'month', 'week']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_results');
    }
};
