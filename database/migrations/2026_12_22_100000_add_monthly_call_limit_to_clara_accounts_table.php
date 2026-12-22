<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Límite mensual de llamadas a la API por empresa (acuerdo con Clara, dic 2026). El acuerdo total
 * es de 20,000 llamadas al mes; la mitad es de otro desarrollo, así que aquí va la mitad de cada
 * empresa: MDI 2,600, Transportes Migar 1,000 y las demás 400. Solo es para avisos (ClaraWarnings):
 * al pasarlo no se frena la actualización. null = services.clara.monthly_call_limit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->unsignedInteger('monthly_call_limit')->nullable()->after('credentials_expire_at');
        });

        DB::table('clara_accounts')->update(['monthly_call_limit' => 400]);
        DB::table('clara_accounts')->where('name', 'Mercantil Distribuidora')->update(['monthly_call_limit' => 2600]);
        DB::table('clara_accounts')->where('name', 'Transportes Migar')->update(['monthly_call_limit' => 1000]);
    }

    public function down(): void
    {
        Schema::table('clara_accounts', function (Blueprint $table) {
            $table->dropColumn('monthly_call_limit');
        });
    }
};
