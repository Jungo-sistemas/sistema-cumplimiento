<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Anexos 8: el último puesto del flujo es "Dirección de Consejo", no "Consejero" (dic 2026). El
 * puesto se guarda como texto en los flujos y en cada solicitud ya capturada, así que se renombra
 * en las dos tablas.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['investment_approval_steps', 'investment_request_approvals'] as $table) {
            DB::table($table)->where('position', 'Consejero')->update(['position' => 'Dirección de Consejo']);
        }
    }

    public function down(): void
    {
        foreach (['investment_approval_steps', 'investment_request_approvals'] as $table) {
            DB::table($table)->where('position', 'Dirección de Consejo')->update(['position' => 'Consejero']);
        }
    }
};
