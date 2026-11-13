<?php

namespace App\Services;

use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\TareaProgramada;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;
use Throwable;

class TareaProgramadaService
{
    public function __construct(
        protected ?SocioService $socioService = null,
        protected ?IntegranteService $integranteService = null,
        protected ?CuotaService $cuotaService = null,
        protected ?AuditoriaService $auditoriaService = null
    ) {
        $this->socioService = $socioService ?? app(SocioService::class);
        $this->integranteService = $integranteService ?? app(IntegranteService::class);
        $this->cuotaService = $cuotaService ?? app(CuotaService::class);
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
    }

    /**
     * Agenda una nueva tarea en la tabla tareas_programadas.
     *
     * @param array $datos Atributos: tipo_tarea, momento_ejecucion, fecha_programada, payload
     * @param int|null $idUsuario ID del usuario que programa la tarea (null para usuario actual)
     * @return TareaProgramada
     * @throws InvalidArgumentException
     */
    public function programarTarea(array $datos, ?int $idUsuario = null): TareaProgramada
    {
        $this->validarDatosProgramacion($datos);

        $tipoTarea = $datos['tipo_tarea'];
        $momento = $datos['momento_ejecucion'] ?? $this->resolverMomentoPorDefecto($tipoTarea);
        $fechaProgramada = isset($datos['fecha_programada']) ? Carbon::parse($datos['fecha_programada']) : null;
        $payload = $datos['payload'] ?? [];
        $idUsuarioCreador = $idUsuario ?? (auth()->check() ? auth()->id() : null);

        // Si es fuera de ciclo y no se indicó fecha_programada, programar inmediatamente
        if ($momento === TareaProgramada::MOMENTO_FUERA_CICLO && $fechaProgramada === null) {
            $fechaProgramada = now();
        }

        return TareaProgramada::create([
            'tipo_tarea'         => $tipoTarea,
            'momento_ejecucion'  => $momento,
            'fecha_programada'   => $fechaProgramada,
            'payload'            => $payload,
            'estado'             => TareaProgramada::ESTADO_PENDIENTE,
            'intentos'           => 0,
            'resultado'          => null,
            'id_usuario_creador' => $idUsuarioCreador,
        ]);
    }

    /**
     * Ejecuta sincrónicamente una tarea programada garantizando idempotencia,
     * captura de errores, estado de ciclo de vida y auditoría con origen PROGRAMADO.
     *
     * @param int|TareaProgramada $tarea
     * @return void
     * @throws Throwable
     */
    public function ejecutarTarea(int|TareaProgramada $tarea): void
    {
        $tareaModel = $tarea instanceof TareaProgramada
            ? $tarea
            : TareaProgramada::findOrFail($tarea);

        // Recargar desde base de datos para validar estado concurrente
        $tareaModel->refresh();

        // 1. Guard de Idempotencia: Si ya fue ejecutada, no re-ejecutar
        if ($tareaModel->esEjecutada()) {
            Log::info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ya se encuentra EJECUTADA. Operación idempotente.");
            return;
        }

        // Si la tarea fue cancelada, ignorar
        if ($tareaModel->esCancelada()) {
            Log::info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} se encuentra CANCELADA. Omitiendo.");
            return;
        }

        // 2. Transición atómica CAS (Compare-And-Swap): PENDIENTE -> EN_PROCESO
        $affected = DB::table('tareas_programadas')
            ->where('id', $tareaModel->id)
            ->where('estado', TareaProgramada::ESTADO_PENDIENTE)
            ->update([
                'estado'     => TareaProgramada::ESTADO_EN_PROCESO,
                'intentos'   => DB::raw('intentos + 1'),
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            Log::info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ya no está PENDIENTE o se encuentra en proceso. Omitiendo ejecución concurrente.");
            return;
        }

        $tareaModel->refresh();

        try {
            // 3. Ejecutar bajo el contexto de auditoría PROGRAMADO / SISTEMAS
            AuditoriaService::ejecutarComoProgramado(function () use ($tareaModel) {
                $this->despacharAccionDominio($tareaModel);
            });

            // 4. Marcar exitosa
            $tareaModel->marcarEjecutada([
                'mensaje'        => "Tarea {$tareaModel->tipo_tarea} ejecutada exitosamente.",
                'finalizado_en'  => now()->toIso8601String(),
            ]);

            Log::info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ({$tareaModel->tipo_tarea}) ejecutada correctamente.");
        } catch (Throwable $e) {
            // 5. Registrar fallo en la tarea sin romper el flujo del llamador
            $tareaModel->marcarFallida($e, [
                'tipo_tarea' => $tareaModel->tipo_tarea,
                'payload'    => $tareaModel->payload,
            ]);

            Log::error("TareaProgramadaService::ejecutarTarea: Falló tarea #{$tareaModel->id} ({$tareaModel->tipo_tarea}): {$e->getMessage()}", [
                'tarea_id'   => $tareaModel->id,
                'exception'  => $e,
            ]);

            // Relanzar para que tests unitarios o Jobs puedan reaccionar
            throw $e;
        }
    }

    /**
     * Procesa todas las tareas pendientes fuera de ciclo cuya fecha_programada <= now().
     * Utilizado por el comando Artisan 'tareas:procesar' y el Scheduler de Kernel.php.
     *
     * @return int Cantidad de tareas ejecutadas exitosamente
     */
    public function procesarTareasPendientesFueraDeCiclo(): int
    {
        $tareas = TareaProgramada::pendientesFueraDeCiclo()->get();
        $ejecutadas = 0;

        foreach ($tareas as $tarea) {
            try {
                $this->ejecutarTarea($tarea);
                $ejecutadas++;
            } catch (Throwable $e) {
                // Aislamiento de fallos: una tarea fallida no interrumpe el procesamiento del lote
                Log::warning("TareaProgramadaService::procesarTareasPendientesFueraDeCiclo: Tarea #{$tarea->id} falló durante procesamiento fuera de ciclo: {$e->getMessage()}");
            }
        }

        return $ejecutadas;
    }

    /**
     * Hook de ejecución sincrónica pre-facturación.
     * Se invoca en CargosController::cargarMensualidades ANTES de leer socios activos.
     *
     * @param string|null $periodo Período en formato 'YYYY-MM'
     * @param Carbon|null $fechaFacturacion Fecha del corte de facturación
     * @return int Cantidad de tareas pre-facturación procesadas exitosamente
     */
    public function ejecutarTareasPreFacturacion(?string $periodo = null, ?Carbon $fechaFacturacion = null): int
    {
        $limite = $periodo
            ? Carbon::parse($periodo . '-01')->endOfMonth()
            : ($fechaFacturacion ? $fechaFacturacion->copy()->endOfMonth() : now()->endOfMonth());

        $tareas = TareaProgramada::pendientesPreFacturacion($limite)->get();
        $ejecutadas = 0;

        foreach ($tareas as $tarea) {
            try {
                $this->ejecutarTarea($tarea);
                $ejecutadas++;
            } catch (Throwable $e) {
                // Registrar error sin detener el hook para los socios restantes
                Log::error("TareaProgramadaService::ejecutarTareasPreFacturacion: Error en tarea pre-facturación #{$tarea->id}: {$e->getMessage()}");
            }
        }

        return $ejecutadas;
    }

    /**
     * Cancela una tarea programada pendiente.
     *
     * @param int|TareaProgramada $tarea
     * @param string|null $motivo
     * @return void
     * @throws LogicException
     */
    public function cancelarTarea(int|TareaProgramada $tarea, ?string $motivo = null): void
    {
        $tareaModel = $tarea instanceof TareaProgramada
            ? $tarea
            : TareaProgramada::findOrFail($tarea);

        if ($tareaModel->esEjecutada()) {
            throw new LogicException("No se puede cancelar la tarea #{$tareaModel->id} porque ya ha sido ejecutada.");
        }

        if ($tareaModel->estado === TareaProgramada::ESTADO_EN_PROCESO) {
            throw new LogicException("No se puede cancelar la tarea #{$tareaModel->id} porque se encuentra actualmente en ejecución (EN_PROCESO).");
        }

        if ($tareaModel->esCancelada()) {
            return;
        }

        $tareaModel->marcarCancelada($motivo ?? 'Cancelada por el administrador');
    }

    // =========================================================================
    // Despachador de Dominio
    // =========================================================================

    /**
     * Enruta la tarea a su método de servicio de dominio correspondiente.
     *
     * @param TareaProgramada $tarea
     * @return void
     * @throws InvalidArgumentException|ModelNotFoundException|Throwable
     */
    protected function despacharAccionDominio(TareaProgramada $tarea): void
    {
        $payload = $tarea->payload ?? [];
        if (!is_array($payload)) {
            throw new InvalidArgumentException("El payload de la tarea #{$tarea->id} debe ser un arreglo asociativo válido.");
        }

        $actor = $payload['actor'] ?? 'Sistema / Tarea Programada #' . $tarea->id;

        switch ($tarea->tipo_tarea) {
            // -----------------------------------------------------------------
            // 1. Baja Temporal de Socio
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para BAJA_TEMPORAL_SOCIO.");
                }
                $motivo = $payload['motivo'] ?? 'Baja temporal agendada pre-facturación';
                $this->socioService->bajaTemporal((int) $idSocio, $motivo, $actor);
                break;

            // -----------------------------------------------------------------
            // 2. Baja Definitiva de Socio
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para BAJA_DEFINITIVA_SOCIO.");
                }
                $motivo = $payload['motivo'] ?? 'Baja definitiva agendada pre-facturación';
                $this->socioService->bajaDefinitiva((int) $idSocio, $motivo, $actor);
                break;

            // -----------------------------------------------------------------
            // 3. Reactivación de Socio
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_REACTIVACION_SOCIO:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para REACTIVACION_SOCIO.");
                }
                $claves = $payload['claves_membresias'] ?? $payload['membresias'] ?? [];
                if (is_string($claves)) {
                    $claves = [$claves];
                }
                if (!empty($payload['clave_membresia'])) {
                    $claves[] = $payload['clave_membresia'];
                }
                $this->socioService->reactivar((int) $idSocio, array_values(array_unique($claves)), $actor);
                break;

            // -----------------------------------------------------------------
            // 4. Baja de Integrante
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_BAJA_INTEGRANTE:
                $idIntegrante = $payload['id_integrante'] ?? $payload['integrante_id'] ?? null;
                if (!$idIntegrante) {
                    throw new InvalidArgumentException("Falta 'id_integrante' en el payload para BAJA_INTEGRANTE.");
                }
                $motivo = $payload['motivo'] ?? 'Baja de integrante agendada';
                $this->integranteService->darDeBaja((int) $idIntegrante, $motivo, $actor);
                break;

            // -----------------------------------------------------------------
            // 5. Reactivación de Integrante
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_REACTIVACION_INTEGRANTE:
                $idIntegrante = $payload['id_integrante'] ?? $payload['integrante_id'] ?? null;
                if (!$idIntegrante) {
                    throw new InvalidArgumentException("Falta 'id_integrante' en el payload para REACTIVACION_INTEGRANTE.");
                }
                $this->integranteService->reactivar((int) $idIntegrante, $actor);
                break;

            // -----------------------------------------------------------------
            // 6. Cambio de Tipo de Membresía
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_CAMBIO_MEMBRESIA:
            case 'CAMBIO_TIPO_MEMBRESIA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveActual = $payload['clave_anterior'] ?? $payload['clave_actual'] ?? $payload['clave_origen'] ?? null;
                $claveNueva = $payload['nueva_clave'] ?? $payload['clave_nueva'] ?? $payload['clave_destino'] ?? null;

                if (!$idSocio || !$claveActual || !$claveNueva) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_actual', 'clave_nueva') para CAMBIO_TIPO_MEMBRESIA.");
                }
                $this->socioService->cambiarMembresia((int) $idSocio, (string) $claveActual, (string) $claveNueva, $actor);
                break;

            // -----------------------------------------------------------------
            // 7. Asignar Membresía Adicional
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_ASIGNACION_MEMBRESIA:
            case 'ASIGNAR_MEMBRESIA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;
                $estado = $payload['estado'] ?? 'MEN';

                if (!$idSocio || !$claveMembresia) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_membresia') para ASIGNAR_MEMBRESIA.");
                }
                $this->socioService->asignarMembresia((int) $idSocio, (string) $claveMembresia, (string) $estado, $actor);
                break;

            // -----------------------------------------------------------------
            // 8. Baja de Membresía Específica
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_BAJA_MEMBRESIA:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;
                $motivo = $payload['motivo'] ?? 'Baja de membresía agendada';

                if (!$idSocio || !$claveMembresia) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_membresia') para BAJA_MEMBRESIA.");
                }
                $this->socioService->bajaMembresia((int) $idSocio, (string) $claveMembresia, $motivo, $actor);
                break;

            // -----------------------------------------------------------------
            // 9. Baja de Cuota Fija (Lockers, etc.)
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_BAJA_CUOTA_FIJA:
                $idSocioCuota = $payload['id_socio_cuota'] ?? $payload['socio_cuota_id'] ?? $payload['id'] ?? null;
                if (!$idSocioCuota) {
                    throw new InvalidArgumentException("Falta 'id_socio_cuota' en el payload para BAJA_CUOTA_FIJA.");
                }
                $motivo = $payload['motivo'] ?? 'Baja de cuota fija agendada';
                $this->cuotaService->darDeBajaCuotaFija((int) $idSocioCuota, $motivo, $actor);
                break;

            // -----------------------------------------------------------------
            // 10. Asignación de Cuota Fija
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA:
            case 'ASIGNAR_CUOTA_FIJA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $idCuota = $payload['id_cuota'] ?? $payload['cuota_id'] ?? null;
                $montoPersonalizado = isset($payload['monto_personalizado']) ? (float) $payload['monto_personalizado'] : null;
                $idLocker = isset($payload['id_locker']) ? (int) $payload['id_locker'] : null;

                if (!$idSocio || !$idCuota) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'id_cuota') para ASIGNACION_CUOTA_FIJA.");
                }
                $this->cuotaService->asignarCuotaFija((int) $idSocio, (int) $idCuota, $montoPersonalizado, $idLocker, $actor);
                break;

            // -----------------------------------------------------------------
            // 11. Actualizar Monto de Cuota en Catálogo General
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA:
            case TareaProgramada::TIPO_ACTUALIZAR_CUOTA:
            case 'ACTUALIZAR_MONTO_CUOTA':
                $idCuota = $payload['id_cuota'] ?? $payload['cuota_id'] ?? $payload['id'] ?? null;
                $nuevoMonto = $payload['nuevo_monto'] ?? $payload['monto'] ?? null;

                if (!$idCuota || $nuevoMonto === null) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_cuota', 'nuevo_monto') para ACTUALIZAR_MONTO_CUOTA.");
                }
                $this->cuotaService->actualizarMontoCuota((int) $idCuota, (float) $nuevoMonto, $actor);
                break;

            // -----------------------------------------------------------------
            // 12. Actualizar Monto Personalizado de Cuota Fija de Socio
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA:
            case 'ACTUALIZAR_MONTO_PERSONALIZADO':
                $idSocioCuota = $payload['id_socio_cuota'] ?? $payload['socio_cuota_id'] ?? $payload['id'] ?? null;
                $nuevoMonto = isset($payload['nuevo_monto'])
                    ? (float) $payload['nuevo_monto']
                    : (isset($payload['monto_personalizado']) ? (float) $payload['monto_personalizado'] : null);
                $textoConcepto = $payload['texto_concepto'] ?? null;
                $posicionTexto = $payload['posicion_texto'] ?? null;

                if (!$idSocioCuota) {
                    throw new InvalidArgumentException("Falta 'id_socio_cuota' en el payload para ACTUALIZAR_MONTO_PERSONALIZADO.");
                }
                $this->cuotaService->actualizarMontoPersonalizado((int) $idSocioCuota, $nuevoMonto, $textoConcepto, $posicionTexto, $actor);
                break;

            // -----------------------------------------------------------------
            // 13. Cambio de Estado de Firma (Habilitar / Deshabilitar)
            // -----------------------------------------------------------------
            case TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para CAMBIO_ESTADO_FIRMA.");
                }
                $habilitar = filter_var(
                    $payload['habilitar'] ?? $payload['estado_firma'] ?? $payload['firma'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                );
                $this->socioService->cambiarEstadoFirma((int) $idSocio, $habilitar, $actor);
                break;

            default:
                throw new InvalidArgumentException("Tipo de tarea programada no soportado: '{$tarea->tipo_tarea}'.");
        }
    }

    // =========================================================================
    // Helpers de Validación y Resolución
    // =========================================================================

    protected function validarDatosProgramacion(array $datos): void
    {
        if (empty($datos['tipo_tarea']) || !is_string($datos['tipo_tarea'])) {
            throw new InvalidArgumentException("El campo 'tipo_tarea' es obligatorio y debe ser un texto válido.");
        }

        if (isset($datos['payload']) && !is_array($datos['payload'])) {
            throw new InvalidArgumentException("El campo 'payload' debe ser un arreglo asociativo.");
        }

        if (isset($datos['momento_ejecucion']) && !in_array($datos['momento_ejecucion'], TareaProgramada::MOMENTOS_VALIDOS, true)) {
            throw new InvalidArgumentException("El momento_ejecucion '{$datos['momento_ejecucion']}' no es válido.");
        }
    }

    protected function resolverMomentoPorDefecto(string $tipoTarea): string
    {
        return match ($tipoTarea) {
            TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
            TareaProgramada::TIPO_ACTUALIZAR_CUOTA,
            TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA,
            'ACTUALIZAR_MONTO_PERSONALIZADO',
            TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA => TareaProgramada::MOMENTO_FUERA_CICLO,
            default => TareaProgramada::MOMENTO_PRE_FACTURACION,
        };
    }
}
