<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogo de KPIs del Cascadeo de objetivos: qué se mide y cómo se interpreta, sin importar
 * el perfil (el nombre visible y la ponderación por perfil viven en cascadeo_profile_kpis).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_kpi_definitions', function (Blueprint $table) {
            $table->id();
            $table->string('key', 50)->unique();
            $table->string('name', 150);
            // moneda · litros · porcentaje · unidades · puntos
            $table->string('unit', 20);
            // higher = más es mejor · lower = menos es mejor (gasto, cartera vencida)
            $table->string('direction', 10)->default('higher');
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_kpi_definitions');
    }
};
