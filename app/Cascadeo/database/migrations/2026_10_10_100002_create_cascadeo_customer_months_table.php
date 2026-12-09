<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Meses en que compró cada cliente (cubo VentasSup), para "litros de nuevos clientes": un
 * cliente es nuevo si no aparece en los meses anteriores. Evita releer los cubos históricos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_customer_months', function (Blueprint $table) {
            $table->id();
            // %Key_Empresa del cubo: la clave de cliente es por empresa
            $table->string('empresa', 10);
            // %Key_Cliente
            $table->string('customer_key', 30);
            $table->unsignedSmallInteger('year');
            $table->unsignedTinyInteger('month');

            $table->unique(['empresa', 'year', 'month', 'customer_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_customer_months');
    }
};
