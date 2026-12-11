<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folios por lista de facturas (ClaraInvoiceFetcher) y búsqueda manual (ClaraInvoiceController):
 * - clara_accounts.invoice_scan: revisión de la lista que quedó a medias (rango y página) para
 *   seguirla en la siguiente actualización sin repetir llamadas.
 * - clara_sync_runs.type: sync (la actualización del día) | manual (folio buscado a mano). Las
 *   manuales cuentan en las llamadas del mes pero no como "ya se actualizó hoy".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->json('invoice_scan')->nullable()->after('sync_cursor');
        });

        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->string('type', 20)->default('sync')->after('clara_account_id');
        });
    }

    public function down(): void
    {
        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->dropColumn('type');
        });

        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->dropColumn('invoice_scan');
        });
    }
};
