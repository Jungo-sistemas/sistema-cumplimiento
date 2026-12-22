<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Desglose de las llamadas a Clara de cada corrida (ClaraClient::KINDS), para el modal de avisos:
 * token, pagos (movimientos), lista de facturas y facturas individuales. api_calls sigue siendo
 * el total; las corridas anteriores a esta migración no tienen desglose (quedan en 0).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->unsignedSmallInteger('token_calls')->default(0)->after('api_calls');
            $table->unsignedSmallInteger('transaction_calls')->default(0)->after('token_calls');
            $table->unsignedSmallInteger('invoice_list_calls')->default(0)->after('transaction_calls');
            $table->unsignedSmallInteger('invoice_single_calls')->default(0)->after('invoice_list_calls');
        });
    }

    public function down(): void
    {
        Schema::table('clara_sync_runs', function (Blueprint $table) {
            $table->dropColumn(['token_calls', 'transaction_calls', 'invoice_list_calls', 'invoice_single_calls']);
        });
    }
};
