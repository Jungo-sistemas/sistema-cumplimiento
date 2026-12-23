<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de cargas al Cascadeo (plantilla de captura manual o exportación de los cubos):
 * qué archivo, quién, cuántas filas y qué errores. Cada meta/resultado guarda el id de la carga
 * que lo escribió por última vez.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_import_runs', function (Blueprint $table) {
            $table->id();
            $table->string('file_name', 255);
            // cubo · manual
            $table->string('origin', 10);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('dry_run')->default(false);
            // ok · failed
            $table->string('status', 10);
            $table->unsignedInteger('rows_read')->default(0);
            $table->unsignedInteger('targets_saved')->default(0);
            $table->unsignedInteger('results_saved')->default(0);
            $table->unsignedInteger('rows_skipped')->default(0);
            $table->json('errors')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_import_runs');
    }
};
