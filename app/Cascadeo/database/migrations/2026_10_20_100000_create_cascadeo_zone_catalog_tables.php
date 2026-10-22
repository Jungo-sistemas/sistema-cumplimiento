<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Catálogos que arma cascadeo:cubo para cruzar los reportes de Finanzas (que vienen por nombre
 * de filial y por medidor) con el árbol del Cascadeo:
 *
 *   cascadeo_zones         filial → clave de zona ("06-01") y región, por nombre ("SAN NICOLAS")
 *   cascadeo_meter_months  ATQ (número económico) o estación (nombre) → supervisor principal del mes
 *                     (el que más litros le vendió; null = la venta no tiene supervisor)
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_zones', function (Blueprint $table) {
            $table->id();
            $table->string('zone_key', 20)->unique();     // "06-01"
            $table->string('empresa', 10);                // "06"
            $table->string('name', 100);                  // "SAN NICOLAS" (normalizado)
            $table->string('region', 50)->nullable();     // "CENTRO"
            $table->timestamps();

            $table->index(['empresa', 'name']);
        });

        Schema::create('cascadeo_meter_months', function (Blueprint $table) {
            $table->id();
            $table->string('zone_key', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            // Número económico sin ceros a la izquierda ("187") o nombre de la estación ("E.C. TERMOROMA")
            $table->string('meter_key', 100);
            // Num_Sup_FTP: casi siempre número de empleado, pero hay textos ("Supervisor Administrativo8")
            $table->string('supervisor_key', 60)->nullable();
            $table->decimal('liters', 14, 2);

            $table->unique(['zone_key', 'year', 'month', 'meter_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_meter_months');
        Schema::dropIfExists('cascadeo_zones');
    }
};
