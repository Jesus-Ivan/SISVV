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
        if (!Schema::hasTable('membresias')) {
            return;
        }

        if (Schema::hasColumn('membresias', 'disponible_tareas_programas')) {
            return;
        }

        $tieneDisponible = Schema::hasColumn('membresias', 'disponible');

        Schema::table('membresias', function (Blueprint $table) use ($tieneDisponible) {
            $columna = $table->boolean('disponible_tareas_programas')->default(true);
            if ($tieneDisponible) {
                $columna->after('disponible');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('membresias')) {
            return;
        }

        if (Schema::hasColumn('membresias', 'disponible_tareas_programas')) {
            Schema::table('membresias', function (Blueprint $table) {
                $table->dropColumn('disponible_tareas_programas');
            });
        }
    }
};
