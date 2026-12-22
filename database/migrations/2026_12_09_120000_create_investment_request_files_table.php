<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Archivos del Anexo 8 de una solicitud de inversión: puede tener varios. Antes solo había uno, en
     * las columnas file_path, original_name, mime_type y file_size de investment_requests; esas
     * columnas no se borran.
     */
    public function up(): void
    {
        Schema::create('investment_request_files', function (Blueprint $table) {
            $table->id();

            $table->foreignId('investment_request_id')
                ->constrained()
                ->cascadeOnDelete();

            $table->string('file_path');
            $table->string('original_name');
            $table->string('mime_type')->nullable();
            $table->unsignedBigInteger('file_size')->nullable();

            $table->timestamps();
        });

        // Las solicitudes que ya existen: su único archivo pasa a la tabla nueva. En el disco no se
        // mueve nada; el renglón apunta al mismo file_path.
        DB::table('investment_requests')
            ->whereNotNull('file_path')
            ->orderBy('id')
            ->each(function ($request) {
                DB::table('investment_request_files')->insert([
                    'investment_request_id' => $request->id,
                    'file_path'             => $request->file_path,
                    'original_name'         => $request->original_name ?? basename($request->file_path),
                    'mime_type'             => $request->mime_type,
                    'file_size'             => $request->file_size,
                    'created_at'            => $request->created_at,
                    'updated_at'            => $request->updated_at,
                ]);
            });
    }

    public function down(): void
    {
        Schema::dropIfExists('investment_request_files');
    }
};
