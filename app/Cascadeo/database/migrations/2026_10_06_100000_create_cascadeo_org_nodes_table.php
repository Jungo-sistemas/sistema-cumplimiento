<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Árbol organizacional del Cascadeo de objetivos: dirección → región → zona → supervisor.
 * Cada usuario ve el nodo que tiene asignado y todo lo que cuelga de él.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_org_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('company_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            // direccion · region · zona · supervisor
            $table->string('kind', 20);
            $table->string('name', 150);
            // Código de negocio: zona "01", región "CENTRO"…
            $table->string('code', 50)->nullable();
            // Solo supervisores: "atq" o "ec" (el PDF les asigna KPIs distintos).
            $table->string('segment', 10)->nullable();
            // Clave del nodo en el cubo de datos (p. ej. %Key_SuperVta); se llena al conectar los datos.
            $table->string('external_key', 50)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['company_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_org_nodes');
    }
};
