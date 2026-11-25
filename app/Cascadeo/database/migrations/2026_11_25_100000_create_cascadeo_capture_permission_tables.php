<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quién captura y quién valida los reales de captura manual (Excel de permisos del piloto, 25 nov
 * 2026), y las capturas que esperan validación.
 *
 *   cascadeo_capture_permissions  permisos asignados a una persona (cascadeo:permisos). Además de
 *                                 estos, hay reglas por nivel en config (cascadeo.captura): p. ej. el
 *                                 gerente de zona captura accidentes e incidentes de su zona.
 *   cascadeo_result_submissions   lo que captura alguien que no es admin. No cuenta en la boleta
 *                                 hasta que se valida; al validarse se escribe en cascadeo_results.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_capture_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 10);   // captura | valida
            // null = todos los KPIs de captura manual
            $table->foreignId('kpi_definition_id')->nullable()->constrained('cascadeo_kpi_definitions')->cascadeOnDelete();
            // null = todos los nodos de sus empresas; si no, ese nodo y los de abajo
            $table->foreignId('org_node_id')->nullable()->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'role', 'kpi_definition_id', 'org_node_id'], 'cascadeo_capture_permissions_unique');
        });

        Schema::create('cascadeo_result_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->foreignId('kpi_definition_id')->constrained('cascadeo_kpi_definitions')->cascadeOnDelete();
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');
            $table->decimal('value', 18, 4);
            $table->string('note', 500)->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('status', 12)->default('pendiente');   // pendiente | validado | rechazado
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index(['org_node_id', 'kpi_definition_id', 'year', 'month'], 'cascadeo_result_submissions_period');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_result_submissions');
        Schema::dropIfExists('cascadeo_capture_permissions');
    }
};
