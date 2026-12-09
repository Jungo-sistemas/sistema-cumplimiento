<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cierre mensual del Cascadeo por empresa. Un mes cerrado no acepta captura manual (pantalla ni
 * plantilla); las cargas desde los cubos sí se permiten. Una fila por mes: al reabrir se llenan
 * reopened_*, y al volver a cerrar se sobreescriben closed_* y se limpian reopened_*.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_period_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('closed_at');
            $table->foreignId('reopened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reopened_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'year', 'month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_period_closures');
    }
};
