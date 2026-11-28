<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('estados_cuenta', function (Blueprint $table) {
            $table->index(['id_socio', 'fecha'], 'idx_ec_socio_fecha');
            $table->index('fecha', 'idx_ec_fecha');
            $table->index(['id_socio', 'id_cuota'], 'idx_ec_socio_cuota');
        });

        Schema::table('anualidades', function (Blueprint $table) {
            $table->index(['id_socio', 'fecha_inicio'], 'idx_anualidades_socio_inicio');
            $table->index(['id_socio', 'fecha_fin'], 'idx_anualidades_socio_fin');
        });

        Schema::table('socios_cuotas', function (Blueprint $table) {
            $table->index('id_socio', 'idx_sc_socio');
            $table->index('id_cuota', 'idx_sc_cuota');
        });

        Schema::table('socios_membresias', function (Blueprint $table) {
            $table->index(['id_socio', 'estado'], 'idx_sm_socio_estado');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('estados_cuenta', function (Blueprint $table) {
            $table->dropIndex('idx_ec_socio_fecha');
            $table->dropIndex('idx_ec_fecha');
            $table->dropIndex('idx_ec_socio_cuota');
        });

        Schema::table('anualidades', function (Blueprint $table) {
            $table->dropIndex('idx_anualidades_socio_inicio');
            $table->dropIndex('idx_anualidades_socio_fin');
        });

        Schema::table('socios_cuotas', function (Blueprint $table) {
            $table->dropIndex('idx_sc_socio');
            $table->dropIndex('idx_sc_cuota');
        });

        Schema::table('socios_membresias', function (Blueprint $table) {
            $table->dropIndex('idx_sm_socio_estado');
        });
    }
};
