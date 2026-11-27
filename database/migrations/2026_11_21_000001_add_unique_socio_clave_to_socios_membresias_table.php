<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX_NAME = 'uq_socios_membresias_socio_clave';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('socios_membresias')) {
            return;
        }

        // Depurar registros históricos duplicados por (id_socio, clave_membresia) antes de crear la restricción única
        $duplicados = DB::table('socios_membresias')
            ->select('id_socio', 'clave_membresia', DB::raw('COUNT(*) as total'))
            ->groupBy('id_socio', 'clave_membresia')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        foreach ($duplicados as $dup) {
            $filas = DB::table('socios_membresias')
                ->where('id_socio', $dup->id_socio)
                ->where('clave_membresia', $dup->clave_membresia)
                ->orderByRaw("CASE WHEN estado != 'CAN' THEN 0 ELSE 1 END ASC, id DESC")
                ->get();

            $conservada = $filas->first();
            $idsEliminar = $filas->slice(1)->pluck('id')->all();

            if (!empty($idsEliminar)) {
                DB::table('socios_membresias')->whereIn('id', $idsEliminar)->delete();

                Log::channel('sistemas')->warning(
                    'Migración socios_membresias: eliminados registros duplicados antes de aplicar índice único.',
                    [
                        'id_socio'        => $dup->id_socio,
                        'clave_membresia' => $dup->clave_membresia,
                        'id_conservado'   => $conservada?->id,
                        'ids_eliminados'  => $idsEliminar,
                    ]
                );
            }
        }

        if (!$this->indiceUnicoExiste()) {
            Schema::table('socios_membresias', function (Blueprint $table) {
                $table->unique(['id_socio', 'clave_membresia'], self::INDEX_NAME);
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasTable('socios_membresias')) {
            return;
        }

        if ($this->indiceUnicoExiste()) {
            Schema::table('socios_membresias', function (Blueprint $table) {
                $table->dropUnique(self::INDEX_NAME);
            });
        }
    }

    private function indiceUnicoExiste(): bool
    {
        $driver = DB::getDriverName();

        try {
            if ($driver === 'mysql') {
                $indexes = DB::select(
                    'SHOW INDEX FROM `socios_membresias` WHERE Key_name = ?',
                    [self::INDEX_NAME]
                );
                return !empty($indexes);
            }

            if ($driver === 'sqlite') {
                $indexes = DB::select("PRAGMA index_list('socios_membresias')");
                foreach ($indexes as $index) {
                    if (($index->name ?? '') === self::INDEX_NAME) {
                        return true;
                    }
                }
                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        return false;
    }
};
