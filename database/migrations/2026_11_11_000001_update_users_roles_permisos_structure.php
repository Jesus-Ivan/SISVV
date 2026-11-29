<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Agregar campo booleano 'activo' a la tabla users
        if (Schema::hasTable('users') && !Schema::hasColumn('users', 'activo')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('activo')->default(true)->after('email');
            });
        }

        // 2. Agregar campo opcional 'clave_departamento' a la tabla roles para escalabilidad por departamento
        if (Schema::hasTable('roles') && !Schema::hasColumn('roles', 'clave_departamento')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->string('clave_departamento', 50)->nullable()->after('descripcion');
            });
        }

        // 3. Asegurar registros base en departamentos
        if (Schema::hasTable('departamentos')) {
            $departamentosBase = [
                ['clave' => 'ADM', 'descripcion' => 'Administración'],
                ['clave' => 'ALM', 'descripcion' => 'Almacén'],
                ['clave' => 'COC', 'descripcion' => 'Cocina'],
                ['clave' => 'LOC', 'descripcion' => 'Lockers'],
                ['clave' => 'PORT', 'descripcion' => 'Entrada Pórtico (Acceso)'],
                ['clave' => 'PV', 'descripcion' => 'Punto de Venta'],
                ['clave' => 'RECEP', 'descripcion' => 'Recepción'],
                ['clave' => 'SIS', 'descripcion' => 'Sistemas'],
            ];

            foreach ($departamentosBase as $depto) {
                DB::table('departamentos')->updateOrInsert(
                    ['clave' => $depto['clave']],
                    ['descripcion' => $depto['descripcion']]
                );
            }
        }

        // 4. Asegurar roles iniciales (Cajero y Mesero) para Punto de Venta
        if (Schema::hasTable('roles')) {
            $rolesBase = [
                ['clave' => 'CAJ', 'descripcion' => 'Cajero', 'clave_departamento' => 'PV'],
                ['clave' => 'MES', 'descripcion' => 'Mesero', 'clave_departamento' => 'PV'],
            ];

            foreach ($rolesBase as $rol) {
                $existe = DB::table('roles')->where('clave', $rol['clave'])->first();
                if (!$existe) {
                    DB::table('roles')->insert($rol);
                } elseif (empty($existe->clave_departamento)) {
                    DB::table('roles')
                        ->where('clave', $rol['clave'])
                        ->update(['clave_departamento' => $rol['clave_departamento']]);
                }
            }
        }

        // 5. Consolidar permisos existentes de PV (deduplicar) y eliminar columna clave_punto_venta
        if (Schema::hasTable('users_permisos') && Schema::hasColumn('users_permisos', 'clave_punto_venta')) {
            $idsConservar = DB::table('users_permisos')
                ->select(DB::raw('MIN(id) as id'))
                ->groupBy('id_user', 'clave_departamento', 'clave_rol')
                ->pluck('id')
                ->toArray();

            if (!empty($idsConservar)) {
                DB::table('users_permisos')
                    ->whereNotIn('id', $idsConservar)
                    ->delete();
            }

            Schema::table('users_permisos', function (Blueprint $table) {
                $table->dropColumn('clave_punto_venta');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('users_permisos') && !Schema::hasColumn('users_permisos', 'clave_punto_venta')) {
            Schema::table('users_permisos', function (Blueprint $table) {
                $table->string('clave_punto_venta', 50)->nullable()->after('clave_departamento');
            });
        }

        if (Schema::hasTable('roles') && Schema::hasColumn('roles', 'clave_departamento')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->dropColumn('clave_departamento');
            });
        }

        if (Schema::hasTable('users') && Schema::hasColumn('users', 'activo')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('activo');
            });
        }
    }
};
