<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta mensual de un KPI para un nodo del árbol (la meta de esa persona en ese mes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->foreignId('kpi_definition_id')->constrained('cascadeo_kpi_definitions')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('target', 18, 4);
            // cubo (importación automática) · manual (captura / plantilla)
            $table->string('origin', 10)->default('manual');
            $table->foreignId('captured_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('import_run_id')->nullable()->constrained('cascadeo_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['org_node_id', 'kpi_definition_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_targets');
    }
};
