<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Folio fiscal desde la API de Clara (ClaraInvoiceFetcher):
 * - invoice_checked_at: cuándo se consultaron las facturas de la transacción. Cada consulta es una
 *   llamada del plan, así que no se repite aunque Clara no haya regresado folio.
 * - invoice_payload: respuesta de Clara tal cual (montos, impuestos, emisor), para consultas futuras.
 * - clara_sync_runs.invoices_found: folios que trajo cada actualización.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clara_transactions', function (Blueprint $table) {
            $table->timestamp('invoice_checked_at')->nullable()->after('invoice_uuid');
            $table->json('invoice_payload')->nullable()->after('invoice_checked_at');
        });

        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->unsignedInteger('invoices_found')->default(0)->after('updated_count');
        });
    }

    public function down(): void
    {
        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->dropColumn('invoices_found');
        });

        Schema::table('clara_transactions', function (Blueprint $table) {
            $table->dropColumn(['invoice_checked_at', 'invoice_payload']);
        });
    }
};
