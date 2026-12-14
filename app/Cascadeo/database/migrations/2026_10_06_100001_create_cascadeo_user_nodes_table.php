<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cascadeo_user_nodes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('org_node_id')->constrained('cascadeo_org_nodes')->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'org_node_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cascadeo_user_nodes');
    }
};
