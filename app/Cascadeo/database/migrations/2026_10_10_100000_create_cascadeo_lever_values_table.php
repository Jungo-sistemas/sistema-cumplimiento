<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Palancas medidas" del Cascadeo: indicadores de apoyo que se muestran junto a un KPI (venta
 * cero, ATQs bajo objetivo…) pero que no califican ni tienen ponderación. Un renglón por nodo,
 * palanca y mes, con el valor a la fecha de la última carga.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_lever_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            // Clave de la palanca (App\Cascadeo\Services\Levers::DEFINITIONS)
            $table->string('lever_key', 50);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            // Último día del mes que cubren los datos
            $table->unsignedTinyInteger('as_of_day')->nullable();
            // Totales para la vista resumida, p. ej. {"choferes": 13, "dias": 75, "litros": 99712}
            $table->json('summary');
            // Renglones del listado (choferes o ATQs)
            $table->json('detail')->nullable();
            $table->string('origin', 10);
            $table->foreignId('import_run_id')->nullable()->constrained('cascadeo_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['org_node_id', 'lever_key', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_lever_values');
    }
};
