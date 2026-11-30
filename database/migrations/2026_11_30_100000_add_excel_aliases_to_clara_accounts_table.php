<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cómo aparece cada cuenta en la columna "Empresa" del Excel de transacciones que se descarga del
 * portal de Clara (p. ej. Mercantil Distribuidora → "MDI"). La importación los propone solos y
 * guarda las equivalencias que se elijan, para no volver a preguntarlas.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->json('excel_aliases')->nullable()->after('rfc');
        });
    }

    public function down(): void
    {
        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->dropColumn('excel_aliases');
        });
    }
};
