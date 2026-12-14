<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Componentes de la meta de litros del supervisor, por mes: contado (base de metas) y crédito
 * (modelo de metas de crédito). La meta del KPI de litros se arma con los dos
 * (SupervisorLitrosTargets); guardarlos aparte permite recargar uno sin perder el otro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_supervisor_targets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('contado', 14, 2)->nullable();
            $table->decimal('credito', 14, 2)->nullable();
            $table->timestamps();

            $table->unique(['org_node_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_supervisor_targets');
    }
};
