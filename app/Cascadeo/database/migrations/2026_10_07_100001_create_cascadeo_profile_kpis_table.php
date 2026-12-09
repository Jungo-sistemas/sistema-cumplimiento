<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qué KPIs le tocan a cada perfil del Cascadeo, con su nombre visible, objetivo, ponderación y
 * palancas. El perfil sale del nodo del árbol (OrgNode::cascadeoProfile()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_profile_kpis', function (Blueprint $table) {
            $table->id();
            // direccion · region · zona · supervisor_atq · supervisor_ec
            $table->string('profile', 30);
            $table->foreignId('kpi_definition_id')->constrained('cascadeo_kpi_definitions')->cascadeOnDelete();
            // Nombre como lo dice el PDF para ese perfil: "Litros vendidos de la zona"
            $table->string('display_name', 150);
            $table->string('objective', 200)->nullable();
            // % de la calificación total; los de un perfil suman 100
            $table->decimal('weight', 5, 2);
            // Lista de textos: ["Venta cero", "Venta diaria ATQ"]
            $table->json('levers')->nullable();
            // De dónde sale el dato: auto (cubos) · manual (captura) · hidden (no se muestra
            // ni cuenta en la calificación). Pensado para que el admin lo cambie sin tocar código.
            $table->string('source', 10)->default('auto');
            // Meta de referencia de la ficha, como texto ("$194 M", "≤ ppto"). La meta numérica
            // mensual de cada persona vive en cascadeo_targets.
            $table->string('target_note', 100)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['profile', 'kpi_definition_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_profile_kpis');
    }
};
