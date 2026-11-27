<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

class TareaProgramada extends Model
{
    use HasFactory;

    protected $table = 'tareas_programadas';
    protected $primaryKey = 'id';

    // =========================================================================
    // Constantes: Momentos de Ejecución (R3)
    // =========================================================================
    public const MOMENTO_PRE_FACTURACION = 'PRE_FACTURACION';
    public const MOMENTO_FUERA_CICLO     = 'FUERA_CICLO';

    // =========================================================================
    // Constantes: Estados del Ciclo de Vida
    // =========================================================================
    public const ESTADO_PENDIENTE  = 'PENDIENTE';
    public const ESTADO_EN_PROCESO = 'EN_PROCESO';
    public const ESTADO_EJECUTADA  = 'EJECUTADA';
    public const ESTADO_FALLIDA    = 'FALLIDA';
    public const ESTADO_CANCELADA  = 'CANCELADA';

    // =========================================================================
    // Constantes: Tipos de Tarea (R3)
    // =========================================================================
    // Pre-Facturación: Membresías y Socios
    public const TIPO_BAJA_TEMPORAL_SOCIO   = 'BAJA_TEMPORAL_SOCIO';
    public const TIPO_BAJA_DEFINITIVA_SOCIO = 'BAJA_DEFINITIVA_SOCIO';
    public const TIPO_REACTIVACION_SOCIO    = 'REACTIVACION_SOCIO';

    // Pre-Facturación: Integrantes de Socio
    public const TIPO_BAJA_INTEGRANTE         = 'BAJA_INTEGRANTE';
    public const TIPO_REACTIVACION_INTEGRANTE = 'REACTIVACION_INTEGRANTE';

    // Pre-Facturación: Membresías de Socio
    public const TIPO_BAJA_MEMBRESIA          = 'BAJA_MEMBRESIA';
    public const TIPO_ASIGNACION_MEMBRESIA    = 'ASIGNACION_MEMBRESIA';
    public const TIPO_CAMBIO_MEMBRESIA        = 'CAMBIO_MEMBRESIA';
    public const TIPO_CAMBIO_ESTADO_MEMBRESIA = 'CAMBIO_ESTADO_MEMBRESIA';

    // Pre-Facturación: Cuotas fijas (Lockers, etc.)
    public const TIPO_BAJA_CUOTA_FIJA       = 'BAJA_CUOTA_FIJA';
    public const TIPO_ASIGNACION_CUOTA_FIJA = 'ASIGNACION_CUOTA_FIJA';

    // Fuera de Ciclo: Cuotas y Firmas
    public const TIPO_ACTUALIZAR_CUOTA                   = 'ACTUALIZAR_CUOTA';
    public const TIPO_ACTUALIZACION_MONTO_CUOTA         = 'ACTUALIZACION_MONTO_CUOTA';
    public const TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA = 'ACTUALIZACION_CUOTA_PERSONALIZADA';
    public const TIPO_CAMBIO_ESTADO_FIRMA               = 'CAMBIO_ESTADO_FIRMA';

    // =========================================================================
    // Catálogos de Validación
    // =========================================================================
    public const MOMENTOS_VALIDOS = [
        self::MOMENTO_PRE_FACTURACION,
        self::MOMENTO_FUERA_CICLO,
    ];

    public const ESTADOS_VALIDOS = [
        self::ESTADO_PENDIENTE,
        self::ESTADO_EN_PROCESO,
        self::ESTADO_EJECUTADA,
        self::ESTADO_FALLIDA,
        self::ESTADO_CANCELADA,
    ];

    public const TIPOS_VALIDOS = [
        self::TIPO_BAJA_TEMPORAL_SOCIO,
        self::TIPO_BAJA_DEFINITIVA_SOCIO,
        self::TIPO_REACTIVACION_SOCIO,
        self::TIPO_BAJA_INTEGRANTE,
        self::TIPO_REACTIVACION_INTEGRANTE,
        self::TIPO_BAJA_MEMBRESIA,
        self::TIPO_ASIGNACION_MEMBRESIA,
        self::TIPO_CAMBIO_MEMBRESIA,
        self::TIPO_CAMBIO_ESTADO_MEMBRESIA,
        self::TIPO_BAJA_CUOTA_FIJA,
        self::TIPO_ASIGNACION_CUOTA_FIJA,
        self::TIPO_ACTUALIZAR_CUOTA,
        self::TIPO_ACTUALIZACION_MONTO_CUOTA,
        self::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA,
        self::TIPO_CAMBIO_ESTADO_FIRMA,
    ];

    protected $fillable = [
        'tipo_tarea',
        'momento_ejecucion',
        'fecha_programada',
        'payload',
        'estado',
        'intentos',
        'resultado',
        'id_usuario_creador',
    ];

    protected $casts = [
        'payload'            => 'array',
        'resultado'          => 'array',
        'fecha_programada'   => 'datetime',
        'intentos'           => 'integer',
        'id_usuario_creador' => 'integer',
        'created_at'         => 'datetime',
        'updated_at'         => 'datetime',
    ];

    // =========================================================================
    // Relaciones Eloquent
    // =========================================================================

    /**
     * Usuario de Sistemas que agendó la tarea.
     */
    public function usuarioCreador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'id_usuario_creador');
    }

    // =========================================================================
    // Query Scopes
    // =========================================================================

    /**
     * Tareas fuera de ciclo pendientes cuya fecha programada ya se ha cumplido.
     */
    public function scopePendientesFueraDeCiclo(Builder $query, ?Carbon $fechaLimite = null): Builder
    {
        $limite = $fechaLimite ?? now();

        return $query->where('momento_ejecucion', self::MOMENTO_FUERA_CICLO)
            ->where('estado', self::ESTADO_PENDIENTE)
            ->where('fecha_programada', '<=', $limite)
            ->orderBy('fecha_programada', 'asc')
            ->orderBy('id', 'asc');
    }

    /**
     * Tareas pre-facturación pendientes para procesar antes del ciclo mensual.
     */
    public function scopePendientesPreFacturacion(Builder $query, ?Carbon $fechaLimite = null): Builder
    {
        $query->where('momento_ejecucion', self::MOMENTO_PRE_FACTURACION)
            ->where('estado', self::ESTADO_PENDIENTE);

        if ($fechaLimite !== null) {
            $query->where(function (Builder $sub) use ($fechaLimite) {
                $sub->whereNull('fecha_programada')
                    ->orWhere('fecha_programada', '<=', $fechaLimite);
            });
        }

        return $query->orderBy('id', 'asc');
    }

    public function scopePorEstado(Builder $query, string|array $estado): Builder
    {
        return is_array($estado)
            ? $query->whereIn('estado', $estado)
            : $query->where('estado', $estado);
    }

    public function scopePorTipo(Builder $query, string|array $tipo): Builder
    {
        return is_array($tipo)
            ? $query->whereIn('tipo_tarea', $tipo)
            : $query->where('tipo_tarea', $tipo);
    }

    public function scopePorMomento(Builder $query, string $momento): Builder
    {
        return $query->where('momento_ejecucion', $momento);
    }

    public function scopeRecientes(Builder $query, int $limit = 50): Builder
    {
        return $query->latest('id')->limit($limit);
    }

    // =========================================================================
    // Métodos de Transición de Estado y Mutación
    // =========================================================================

    public function esPendiente(): bool
    {
        return $this->estado === self::ESTADO_PENDIENTE;
    }

    public function esEnProceso(): bool
    {
        return $this->estado === self::ESTADO_EN_PROCESO;
    }

    public function esEjecutada(): bool
    {
        return $this->estado === self::ESTADO_EJECUTADA;
    }

    public function esFallida(): bool
    {
        return $this->estado === self::ESTADO_FALLIDA;
    }

    public function esCancelada(): bool
    {
        return $this->estado === self::ESTADO_CANCELADA;
    }

    public function marcarEnProceso(): bool
    {
        $this->estado = self::ESTADO_EN_PROCESO;
        $this->incrementarIntentos();
        return $this->save();
    }

    public function marcarEjecutada(?array $resultado = null): bool
    {
        $this->estado = self::ESTADO_EJECUTADA;
        if ($resultado !== null) {
            $this->resultado = array_merge($this->resultado ?? [], $resultado, [
                'ejecutado_en' => now()->toIso8601String(),
            ]);
        }
        return $this->save();
    }

    public function marcarFallida(string|Throwable $error, ?array $detalles = null): bool
    {
        $this->estado = self::ESTADO_FALLIDA;
        $errorMensaje = $error instanceof Throwable ? $error->getMessage() : $error;
        $trace = $error instanceof Throwable ? substr($error->getTraceAsString(), 0, 1500) : null;

        $this->resultado = array_merge($this->resultado ?? [], [
            'error'       => $errorMensaje,
            'trace'       => $trace,
            'detalles'    => $detalles,
            'fallido_en'  => now()->toIso8601String(),
        ]);

        return $this->save();
    }

    public function marcarCancelada(?string $motivo = null): bool
    {
        $this->estado = self::ESTADO_CANCELADA;
        $this->resultado = array_merge($this->resultado ?? [], [
            'motivo_cancelacion' => $motivo ?? 'Cancelada por el administrador',
            'cancelado_en'       => now()->toIso8601String(),
        ]);
        return $this->save();
    }

    public function incrementarIntentos(): int
    {
        $this->intentos = ($this->intentos ?? 0) + 1;
        return $this->intentos;
    }
}
