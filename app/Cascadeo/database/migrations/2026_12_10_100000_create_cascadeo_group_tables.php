<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Vista de grupo: las unidades de negocio del grupo y sus objetivos estratégicos con la meta del
 * año (Excel "Hoshins", cascadeo:objetivos-grupo). Van aparte del árbol cascadeo_org_nodes: no
 * todas las unidades tienen empresa en el sistema y el árbol de MDI no cambia.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_group_units', function (Blueprint $table) {
            $table->id();
            // "Unidad de Negocio" del Excel: la llave para volver a cargar
            $table->string('name', 100)->unique();
            $table->foreignId('company_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cascadeo_group_objectives', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_unit_id')->constrained('cascadeo_group_units')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            // "No" del Excel
            $table->unsignedInteger('number');
            $table->string('objective', 255);
            // "Meta AAAA" tal cual viene (texto: "Utilidad neta $47 M", "Medir NPS y definir meta"); null = sin meta
            $table->text('target')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['year', 'number']);
            $table->index(['group_unit_id', 'year']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_group_objectives');
        Schema::dropIfExists('cascadeo_group_units');
    }
};
