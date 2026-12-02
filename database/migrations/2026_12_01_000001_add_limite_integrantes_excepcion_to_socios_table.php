<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega límite excepcional de integrantes por socio (NULL = aplica regla estándar).
     */
    public function up(): void
    {
        if (Schema::hasTable('socios') && !Schema::hasColumn('socios', 'limite_integrantes_excepcion')) {
            Schema::table('socios', function (Blueprint $table) {
                $table->unsignedTinyInteger('limite_integrantes_excepcion')
                    ->nullable()
                    ->default(null)
                    ->after('firma');
            });
        }
    }

    /**
     * Revierte la columna de límite excepcional de integrantes.
     */
    public function down(): void
    {
        if (Schema::hasTable('socios') && Schema::hasColumn('socios', 'limite_integrantes_excepcion')) {
            Schema::table('socios', function (Blueprint $table) {
                $table->dropColumn('limite_integrantes_excepcion');
            });
        }
    }
};
