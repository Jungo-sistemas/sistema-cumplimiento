<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vista de grupo: KPIs de cada unidad de negocio con su meta de cada mes, desde los archivos
 * "Objetivos KPIs y metas mensuales AAAA" (hoja "Objetivos KPIs metas mensuales"; cascadeo:kpis-grupo).
 * Son los objetivos del Gerente / Director de la unidad. El real (captura) va después.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_group_kpis', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_unit_id')->constrained('cascadeo_group_units')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // "#" del archivo: "1.1", "3", …
            $table->string('number', 20);
            $table->string('objective', 255)->nullable();
            $table->text('name');
            // "Origen del KPI" (Hoshin 2027, Tablero, Ambos, Propuesta…) y "¿Plan Estratégico?" (Sí – Empuje…)
            $table->string('origin', 60)->nullable();
            $table->string('strategic', 60)->nullable();
            $table->string('unit', 60)->nullable();
            // up: más es mejor · down: menos es mejor
            $table->string('direction', 4)->default('up');
            // Los % vienen como fracción (0.95 = 95 %)
            $table->boolean('is_percent')->default(false);
            $table->decimal('base_value', 24, 8)->nullable();
            $table->string('base_text', 255)->nullable();
            $table->decimal('annual_value', 24, 8)->nullable();
            $table->string('annual_text', 255)->nullable();
            // Celda en amarillo o "Por definir": meta por definir o por confirmar con la unidad
            $table->boolean('annual_pending')->default(false);
            $table->text('source')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['group_unit_id', 'year']);
        });

        Schema::create('cascadeo_group_kpi_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_kpi_id')->constrained('cascadeo_group_kpis')->cascadeOnDelete();
            $table->unsignedTinyInteger('month');
            $table->decimal('value', 24, 8)->nullable();
            // Lo que trae la celda cuando no es número ("Línea base medida", "Por definir")
            $table->string('text', 255)->nullable();
            $table->boolean('is_pending')->default(false);
            $table->timestamps();

            $table->unique(['group_kpi_id', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_group_kpi_targets');
        Schema::dropIfExists('cascadeo_group_kpis');
    }
};
