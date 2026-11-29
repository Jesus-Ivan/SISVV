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
        if (Schema::hasTable('puntos_venta') && !Schema::hasColumn('puntos_venta', 'activo')) {
            Schema::table('puntos_venta', function (Blueprint $table) {
                $table->boolean('activo')->default(true);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('puntos_venta') && Schema::hasColumn('puntos_venta', 'activo')) {
            Schema::table('puntos_venta', function (Blueprint $table) {
                $table->dropColumn('activo');
            });
        }
    }
};

