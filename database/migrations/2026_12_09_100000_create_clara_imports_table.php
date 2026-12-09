<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bitácora de importaciones del Excel de Clara (ClaraImportController):
 * - clara_imports: quién subió qué archivo, cuándo y qué resultó (nuevas, actualizadas, sin cambio).
 * - clara_import_changes: cada campo que cambió en una transacción que ya existía (antes → después).
 *   Las transacciones nuevas no se detallan aquí; solo se cuentan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clara_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('file_name');
            $table->string('status', 20)->default('running');     // running | ok | error
            $table->unsignedInteger('rows')->default(0);           // filas leídas de las empresas elegidas
            $table->unsignedInteger('created_count')->default(0);
            $table->unsignedInteger('updated_count')->default(0);
            $table->unsignedInteger('unchanged_count')->default(0);
            $table->unsignedInteger('duplicates_in_file')->default(0);
            $table->json('mapping')->nullable();                   // {"MDI": "Mercantil Distribuidora", …}
            $table->text('error')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('clara_import_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clara_import_id')->constrained()->cascadeOnDelete();
            $table->foreignId('clara_transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->uuid('transaction_uuid');
            $table->string('field', 40);
            $table->text('old_value')->nullable();
            $table->text('new_value')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['clara_import_id', 'transaction_uuid']);
            $table->index('transaction_uuid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('clara_import_changes');
        Schema::dropIfExists('clara_imports');
    }
};
