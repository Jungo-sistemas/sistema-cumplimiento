<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Transacciones de Tarjeta Clara, una por uuid de Clara (el mismo que el "ID de Transacción" del
 * Excel que se descarga del portal), así que la API y la carga de Excel nunca se duplican.
 *
 * - Lo de la API: montos, fechas (operación, contable, última actualización), comercio, tarjeta,
 *   titular, estado, factura / anexos, estatus contable y de validación, periodo de facturación.
 * - Lo que solo trae el Excel (o, después, los catálogos de usuarios): correo y grupos del titular,
 *   ubicación, aprobación y aprobador, folio fiscal.
 * - source: de dónde vino el último dato (api | excel). payload: la respuesta tal cual de la API,
 *   para revisar diferencias con la documentación de Clara.
 *
 * clara_sync_runs: bitácora de cada actualización contra la API. Sirve para la regla de una
 * actualización al día por empresa (synced_on es el día de Ciudad de México) y para saber cuántas
 * llamadas se gastan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clara_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clara_account_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            $table->string('type', 20)->nullable();             // PURCHASE | REFUND | FEE | CREDIT | PAYMENT
            $table->string('status', 30)->nullable();           // AUTHORIZED | REJECTED | NOTIFICATION | PRE_AUTHORIZED …

            $table->date('operation_date')->nullable();
            $table->date('accounting_date')->nullable();
            $table->date('last_update_date')->nullable();

            $table->string('merchant_name')->nullable();
            $table->string('merchant_category', 100)->nullable();
            $table->unsignedSmallInteger('merchant_category_code')->nullable();
            $table->string('mcc', 10)->nullable();

            $table->decimal('amount_mxn', 14, 2)->default(0);
            $table->decimal('original_amount', 14, 2)->nullable();
            $table->string('original_currency', 3)->nullable();

            $table->uuid('card_uuid')->nullable();
            $table->string('card_last4', 4)->nullable();
            $table->uuid('holder_uuid')->nullable();
            $table->string('holder_name')->nullable();
            $table->string('holder_email')->nullable();
            $table->string('holder_groups')->nullable();
            $table->string('location')->nullable();

            $table->string('authorization_number', 30)->nullable();
            $table->boolean('has_invoice')->default(false);
            $table->boolean('has_attachments')->default(false);
            $table->string('invoice_uuid', 50)->nullable();     // folio fiscal (del Excel o de /invoices)
            $table->string('approval_status', 30)->nullable();
            $table->string('approver_name')->nullable();
            $table->string('validation_status', 30)->nullable();
            $table->string('accounting_status', 30)->nullable();
            $table->date('billing_period_start')->nullable();
            $table->date('billing_period_end')->nullable();
            $table->json('labels')->nullable();
            $table->text('comment')->nullable();

            $table->string('source', 10)->default('api');       // api | excel
            $table->json('payload')->nullable();
            $table->timestamps();

            $table->index(['clara_account_id', 'operation_date']);
            $table->index(['status', 'operation_date']);
            $table->index('holder_uuid');
        });

        Schema::create('clara_sync_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clara_account_id')->constrained()->cascadeOnDelete();
            $table->date('synced_on');                          // día de Ciudad de México
            $table->string('status', 20)->default('running');   // running | ok | error
            $table->unsignedSmallInteger('api_calls')->default(0);
            $table->unsignedInteger('fetched')->default(0);
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->date('window_start')->nullable();           // desde qué última actualización se pidió
            $table->text('error')->nullable();
            $table->foreignId('triggered_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->index(['clara_account_id', 'synced_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clara_sync_runs');
        Schema::dropIfExists('clara_transactions');
    }
};
