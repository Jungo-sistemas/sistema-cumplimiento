<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Quién y cuándo cambió el flujo de Anexos 8 de una razón social desde la app ("Flujos de
     * aprobación"). Con esto, `investments:sync-approval-flows` ya no rehace ese flujo desde el
     * archivo (se perderían los cambios), salvo que se le pida con --sobrescribir-editados.
     */
    public function up(): void
    {
        Schema::table('investment_entities', function (Blueprint $table) {
            $table->foreignId('flow_edited_by')->nullable()->after('is_active')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('flow_edited_at')->nullable()->after('flow_edited_by');
        });
    }

    public function down(): void
    {
        Schema::table('investment_entities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('flow_edited_by');
            $table->dropColumn('flow_edited_at');
        });
    }
};
