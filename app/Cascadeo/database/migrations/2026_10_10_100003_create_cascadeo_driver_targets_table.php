<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meta mensual de contado de cada chofer / despachador (export de la base de metas: "metas por
 * supervisor por chofer <mes>.csv"). Alimenta la palanca "Cumplimiento de meta de contado por
 * chofer" del supervisor; incluye a los que no vendieron en el mes (el cubo solo trae ventas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_driver_targets', function (Blueprint $table) {
            $table->id();
            // Supervisor al que pertenece el chofer según la base de metas
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            // Número de empleado = Num_Emp_FTP del cubo
            $table->string('driver_key', 20);
            $table->string('driver_name', 150)->nullable();
            $table->decimal('target', 14, 2);
            $table->foreignId('import_run_id')->nullable()->constrained('cascadeo_import_runs')->nullOnDelete();
            $table->timestamps();

            $table->unique(['year', 'month', 'driver_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_driver_targets');
    }
};
