<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cuentas de Tarjeta Clara: una por cada juego de credenciales de la API (Clara da una key por
 * razón social). Cada una pertenece a una empresa del sistema, de donde salen los permisos; una
 * empresa puede tener varias (BIOMEX → IBPME y Parque Estrella).
 *
 * - is_active: la empresa usa Tarjeta Clara; apagada, no se sincroniza.
 * - client_secret: cifrado con APP_KEY (cast "encrypted" en ClaraAccount).
 * - El certificado y la llave privada NO van en la base: viven en el disco "private"
 *   (storage/app/private/clara/{id}/), fuera de public/ y de git.
 * - credentials_expire_at: vencimiento del proyecto de credenciales (máx. 360 días); se lee del
 *   certificado al subirlo, para avisar antes de que deje de funcionar.
 * - sync_cursor: hasta qué fecha de última actualización (audit.lastUpdateDate) ya se bajó.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clara_accounts', function (Blueprint $table) {
            $table->id();
            // restrict: no se borra una empresa con cuentas de Clara (SuperAdminController lo avisa).
            $table->foreignId('company_id')->constrained()->restrictOnDelete();
            $table->string('name', 150);                    // razón social como aparece en Clara
            $table->string('rfc', 13)->nullable();
            $table->boolean('is_active')->default(true);

            $table->string('project_name', 50)->nullable(); // p. ej. "API2026"
            $table->string('client_id')->nullable()->unique();
            $table->text('client_secret')->nullable();
            $table->timestamp('credentials_expire_at')->nullable();

            $table->timestamp('last_synced_at')->nullable();
            $table->string('last_sync_status', 20)->nullable(); // ok | error
            $table->text('last_sync_error')->nullable();
            $table->date('sync_cursor')->nullable();

            $table->timestamps();

            $table->unique(['company_id', 'name']);
            $table->index(['is_active', 'credentials_expire_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clara_accounts');
    }
};
