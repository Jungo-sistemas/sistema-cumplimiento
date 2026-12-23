<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Resumen mensual de venta ATQ por chofer (cubo VentasSup). Sirve de universo y de tasa diaria
 * para "venta cero por chofer" del mes siguiente, sin tener que releer el cubo del mes anterior
 * (los exports de varios meses pesan GBs).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_driver_months', function (Blueprint $table) {
            $table->id();
            // Empresa-filial del cubo, igual que cascadeo_org_nodes.external_key de la zona: "06-01"
            $table->string('zone_key', 20);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            // Num_Emp_FTP
            $table->string('driver_key', 20);
            $table->string('driver_name', 150)->nullable();
            // Num_Sup_FTP de su última venta del mes: casi siempre número de empleado, pero hay
            // textos ("Supervisor Administrativo8")
            $table->string('supervisor_key', 60)->nullable();
            $table->unsignedTinyInteger('days_with_sales');
            $table->decimal('liters', 14, 2);
            $table->timestamps();

            $table->unique(['zone_key', 'year', 'month', 'driver_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_driver_months');
    }
};
