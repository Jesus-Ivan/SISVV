<?php

namespace App\Models;

use App\Constants\AlmacenConstants;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class Bodega extends Model
{
    use HasFactory;

    //Nombre de la tabla
    protected $table = 'bodegas';
    //Propiedades restringidas para asignacion masiva
    protected $guarded = [];
    //Clave primaria
    protected $primaryKey = 'clave';
    //Desactivar el autoincremento
    public $incrementing = false;
    protected $keyType = 'string';

    /**
     * Obtiene las claves de bodegas asociadas a puntos de venta ocultos o inactivos.
     */
    public static function getClavesBodegasInactivas(): array
    {
        if (!Schema::hasTable('puntos_venta') || !Schema::hasColumn('puntos_venta', 'activo')) {
            return [];
        }

        $puntosInactivos = PuntoVenta::where('activo', false)->pluck('clave')->toArray();
        if (empty($puntosInactivos)) {
            return [];
        }

        $clavesBodegas = [];
        foreach ($puntosInactivos as $clavePv) {
            $clavesBodegas[] = AlmacenConstants::getStockColumna($clavePv);
            $clavesBodegas[] = 'stock_' . strtolower($clavePv);
        }

        if (Schema::hasTable('productos_bodegas')) {
            $bodegasAsociadas = DB::table('productos_bodegas')
                ->whereIn('clave_punto', $puntosInactivos)
                ->pluck('clave_bodega')
                ->toArray();
            $clavesBodegas = array_merge($clavesBodegas, $bodegasAsociadas);
        }

        // Proteger bodegas generales centrales
        return array_values(array_diff(array_unique(array_filter($clavesBodegas)), ['stock_alm', 'stock_coc']));
    }

    /**
     * Scope para filtrar únicamente bodegas activas (excluye bodegas de puntos de venta ocultos).
     */
    public function scopeActivas(Builder $query): Builder
    {
        $clavesInactivas = self::getClavesBodegasInactivas();
        if (!empty($clavesInactivas)) {
            $query->whereNotIn('clave', $clavesInactivas);
        }
        return $query;
    }
}
