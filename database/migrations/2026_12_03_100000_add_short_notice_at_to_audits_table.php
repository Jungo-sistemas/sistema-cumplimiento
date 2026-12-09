<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cuándo el auditor confirmó una fecha con menos de las horas mínimas de anticipación
     * (config auditorias.horas_minimas_aviso). Null = se programó con tiempo.
     */
    public function up(): void
    {
        Schema::table('audits', function (Blueprint $table) {
            $table->timestamp('short_notice_at')->nullable()->after('notice_sent_at');
        });
    }

    public function down(): void
    {
        Schema::table('audits', function (Blueprint $table) {
            $table->dropColumn('short_notice_at');
        });
    }
};
