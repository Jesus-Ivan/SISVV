<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use RuntimeException;

class MovimientoAuditoria extends Model
{
    use HasFactory;

    protected $table = 'movimientos_auditoria';
    protected $primaryKey = 'id';

    // =========================================================================
    // Constantes: Tipos de Movimiento (R1, R2, R3)
    // =========================================================================
    // Socios y Membresías
    public const TIPO_ALTA_SOCIO              = 'ALTA_SOCIO';
    public const TIPO_BAJA_TEMPORAL_MEMBRESIA     = 'BAJA_TEMPORAL_MEMBRESIA';
    public const TIPO_BAJA_DEFINITIVA_SOCIO       = 'BAJA_DEFINITIVA_SOCIO';
    public const TIPO_REACTIVACION_SOCIO          = 'REACTIVACION_SOCIO';
    public const TIPO_CAMBIO_TIPO_MEMBRESIA       = 'CAMBIO_TIPO_MEMBRESIA';
    public const TIPO_CAMBIO_ESTADO_MEMBRESIA     = 'CAMBIO_ESTADO_MEMBRESIA';
    public const TIPO_ADQUISICION_MEMBRESIA_EXTRA = 'ADQUISICION_MEMBRESIA_EXTRA';
    public const TIPO_BAJA_MEMBRESIA              = 'BAJA_MEMBRESIA';

    // Anualidades
    public const TIPO_ACTIVACION_ANUALIDAD        = 'ACTIVACION_ANUALIDAD';
    public const TIPO_DESACTIVACION_ANUALIDAD     = 'DESACTIVACION_ANUALIDAD';

    // Lockers
    public const TIPO_ASIGNACION_LOCKER           = 'ASIGNACION_LOCKER';
    public const TIPO_BAJA_LOCKER                 = 'BAJA_LOCKER';
    public const TIPO_TRANSFERENCIA_LOCKER        = 'TRANSFERENCIA_LOCKER';
    public const TIPO_MANTENIMIENTO_LOCKER        = 'MANTENIMIENTO_LOCKER';

    // Integrantes
    public const TIPO_REGISTRO_INTEGRANTE         = 'REGISTRO_INTEGRANTE';
    public const TIPO_ELIMINACION_INTEGRANTE      = 'ELIMINACION_INTEGRANTE';
    public const TIPO_REACTIVACION_INTEGRANTE     = 'REACTIVACION_INTEGRANTE';

    // Cuotas fijas y catálogo
    public const TIPO_ASIGNACION_CUOTA_FIJA       = 'ASIGNACION_CUOTA_FIJA';
    public const TIPO_CAMBIO_CUOTA_FIJA           = 'CAMBIO_CUOTA_FIJA';
    public const TIPO_BAJA_CUOTA_FIJA             = 'BAJA_CUOTA_FIJA';
    public const TIPO_ACTUALIZACION_CUOTA_CATALOGO = 'ACTUALIZACION_CUOTA_CATALOGO';
    public const TIPO_ACTUALIZACION_MONTO_CUOTA   = 'ACTUALIZACION_MONTO_CUOTA';

    // Firmas
    public const TIPO_ACTIVACION_FIRMA            = 'ACTIVACION_FIRMA';
    public const TIPO_DESACTIVACION_FIRMA         = 'DESACTIVACION_FIRMA';

    // Recibos y Estados de Cuenta
    public const TIPO_CANCELACION_RECIBO          = 'CANCELACION_RECIBO';
    public const TIPO_ELIMINACION_CARGO_ESTADO_CUENTA = 'ELIMINACION_CARGO_ESTADO_CUENTA';

    // =========================================================================
    // Constantes: Orígenes de Movimiento
    // =========================================================================
    public const ORIGEN_MANUAL     = 'MANUAL';
    public const ORIGEN_PROGRAMADO = 'PROGRAMADO';

    // =========================================================================
    // Constantes: Departamentos Clave
    // =========================================================================
    public const DEPTO_RECEPCION      = 'RECEP';
    public const DEPTO_SISTEMAS       = 'SIS';
    public const DEPTO_ADMINISTRACION = 'ADM';
    public const DEPTO_ALMACEN        = 'ALM';
    public const DEPTO_LOCKERS        = 'LOC';
    public const DEPTO_PUNTOS_VENTA   = 'PV';
    public const DEPTO_COCINA         = 'COC';
    public const DEPTO_PORTICO        = 'PORT';
    public const DEPTO_ACCESO         = 'PORT';
    public const DEPTO_JOB_AUTOMATICO = 'JOB_AUTOMATICO';

    // =========================================================================
    // Listas de Constantes Válidas
    // =========================================================================
    public const TIPOS_VALIDOS = [
        self::TIPO_ALTA_SOCIO,
        self::TIPO_BAJA_TEMPORAL_MEMBRESIA,
        self::TIPO_BAJA_DEFINITIVA_SOCIO,
        self::TIPO_REACTIVACION_SOCIO,
        self::TIPO_CAMBIO_TIPO_MEMBRESIA,
        self::TIPO_CAMBIO_ESTADO_MEMBRESIA,
        self::TIPO_ADQUISICION_MEMBRESIA_EXTRA,
        self::TIPO_BAJA_MEMBRESIA,
        self::TIPO_REGISTRO_INTEGRANTE,
        self::TIPO_ELIMINACION_INTEGRANTE,
        self::TIPO_REACTIVACION_INTEGRANTE,
        self::TIPO_ASIGNACION_CUOTA_FIJA,
        self::TIPO_CAMBIO_CUOTA_FIJA,
        self::TIPO_BAJA_CUOTA_FIJA,
        self::TIPO_ACTUALIZACION_CUOTA_CATALOGO,
        self::TIPO_ACTUALIZACION_MONTO_CUOTA,
        self::TIPO_ACTIVACION_FIRMA,
        self::TIPO_DESACTIVACION_FIRMA,
        self::TIPO_CANCELACION_RECIBO,
        self::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA,
        self::TIPO_ACTIVACION_ANUALIDAD,
        self::TIPO_DESACTIVACION_ANUALIDAD,
        self::TIPO_ASIGNACION_LOCKER,
        self::TIPO_BAJA_LOCKER,
        self::TIPO_TRANSFERENCIA_LOCKER,
        self::TIPO_MANTENIMIENTO_LOCKER,
    ];

    public const ORIGENES_VALIDOS = [
        self::ORIGEN_MANUAL,
        self::ORIGEN_PROGRAMADO,
    ];

    protected $fillable = [
        'tipo_movimiento',
        'entidad_tipo',
        'entidad_id',
        'id_socio',
        'socio_nombre',
        'id_usuario',
        'usuario_nombre',
        'departamento',
        'origen',
        'datos_anteriores',
        'datos_nuevos',
        'descripcion',
    ];

    protected $casts = [
        'id_socio'         => 'integer',
        'id_usuario'       => 'integer',
        'datos_anteriores' => 'array',
        'datos_nuevos'     => 'array',
        'created_at'       => 'datetime',
        'updated_at'       => 'datetime',
    ];

    /**
     * Protección de inmutabilidad estricta: prohíbe modificaciones y eliminaciones.
     */
    protected static function booted()
    {
        static::updating(function () {
            throw new RuntimeException('Los registros de auditoría son inmutables y no pueden modificarse.');
        });

        static::deleting(function () {
            throw new RuntimeException('Los registros de auditoría son inmutables y no pueden eliminarse.');
        });
    }

    /**
     * Relación con el socio afectado (incluye registros soft-deleted).
     */
    public function socio(): BelongsTo
    {
        return $this->belongsTo(Socio::class, 'id_socio')->withTrashed();
    }

    /**
     * Relación con el usuario autor de la acción (null en tareas automáticas).
     */
    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario');
    }

    /**
     * Catálogo completo de tipos de movimiento válidos.
     */
    public static function tiposValidos(): array
    {
        return self::TIPOS_VALIDOS;
    }

    /**
     * Catálogo de orígenes válidos.
     */
    public static function origenesValidos(): array
    {
        return self::ORIGENES_VALIDOS;
    }

    /**
     * Indica si el movimiento fue ejecutado por una tarea programada.
     */
    public function esProgramado(): bool
    {
        return $this->origen === self::ORIGEN_PROGRAMADO;
    }

    /**
     * Indica si el movimiento fue ejecutado manualmente por un usuario.
     */
    public function esManual(): bool
    {
        return $this->origen === self::ORIGEN_MANUAL;
    }

    // =========================================================================
    // Query Scopes
    // =========================================================================

    public function scopePorSocio(Builder $query, int $idSocio): Builder
    {
        return $query->where('id_socio', $idSocio);
    }

    public function scopePorTipo(Builder $query, string|array $tipo): Builder
    {
        return is_array($tipo)
            ? $query->whereIn('tipo_movimiento', $tipo)
            : $query->where('tipo_movimiento', $tipo);
    }

    public function scopePorEntidad(Builder $query, string $entidadTipo, string|int|null $entidadId = null): Builder
    {
        $query->where('entidad_tipo', $entidadTipo);
        if ($entidadId !== null) {
            $query->where('entidad_id', (string) $entidadId);
        }
        return $query;
    }

    public function scopePorRangoFechas(Builder $query, string|Carbon $desde, string|Carbon|null $hasta = null): Builder
    {
        $desdeCarbon = Carbon::parse($desde)->startOfDay();
        $hastaCarbon = $hasta ? Carbon::parse($hasta)->endOfDay() : Carbon::parse($desde)->endOfDay();

        return $query->whereBetween('created_at', [$desdeCarbon, $hastaCarbon]);
    }

    public function scopePorOrigen(Builder $query, string $origen): Builder
    {
        return $query->where('origen', $origen);
    }

    public function scopePorDepartamento(Builder $query, string $departamento): Builder
    {
        return $query->where('departamento', $departamento);
    }

    public function scopePorUsuario(Builder $query, int $idUsuario): Builder
    {
        return $query->where('id_usuario', $idUsuario);
    }

    public function scopeRecientes(Builder $query, int $limit = 50): Builder
    {
        return $query->latest('id')->limit($limit);
    }
}
