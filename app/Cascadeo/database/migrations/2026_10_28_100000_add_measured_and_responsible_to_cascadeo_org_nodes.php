<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Organigrama completo de MDI en el árbol del Cascadeo, aunque solo se midan algunas zonas:
 *
 *   is_measured     el nodo recibe datos (cargas, captura, boleta). Los nodos del organigrama
 *                   que están fuera del piloto existen solo para el árbol del resumen.
 *   responsible     nombre de quien ocupa el puesto según el organigrama (gerente o supervisor),
 *   responsible_key y su número de empleado; se muestra cuando el nodo no tiene usuario asignado.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cascadeo_org_nodes', function (Blueprint $table) {
            $table->boolean('is_measured')->default(true)->after('is_active');
            $table->string('responsible', 150)->nullable()->after('is_measured');
            $table->string('responsible_key', 50)->nullable()->after('responsible');
        });
    }

    public function down(): void
    {
        Schema::table('cascadeo_org_nodes', function (Blueprint $table) {
            $table->dropColumn(['is_measured', 'responsible', 'responsible_key']);
        });
    }
};
