<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Criterios que la IA eligió para el checklist de una versión de un procedimiento con más de 50
     * puntos (ChecklistCriteriaSelector). Se elige una sola vez por versión; steps_hash es la huella de
     * la lista completa: si el lector cambia y la lista ya no es la misma, se vuelve a elegir.
     */
    public function up(): void
    {
        Schema::create('checklist_selections', function (Blueprint $table) {
            $table->id();

            $table->foreignId('regulation_version_id')
                ->unique()
                ->constrained()
                ->cascadeOnDelete();

            $table->string('steps_hash', 64);
            $table->json('numeros');
            $table->string('model')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('checklist_selections');
    }
};
