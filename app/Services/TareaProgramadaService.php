<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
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
    /**
     * Errores acumulados en la ejecución más reciente de ejecutarTareasPreFacturacion().
     */
    protected array $ultimosErroresPreFacturacion = [];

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
     * Retorna los errores capturados durante la última corrida de ejecutarTareasPreFacturacion()
     * para su propagación hacia FacturacionService / CargarMensualidades.
     */
    public function obtenerUltimosErroresPreFacturacion(): array
    {
        return $this->ultimosErroresPreFacturacion;
    }

    /**
     * Agenda una nueva tarea en la tabla tareas_programadas.
     */
    public function programarTarea(array $datos, ?int $idUsuario = null): TareaProgramada
    {
        $this->validarDatosProgramacion($datos);

        $tipoTarea = $datos['tipo_tarea'];
        $momento = $datos['momento_ejecucion'] ?? $this->resolverMomentoPorDefecto($tipoTarea);
        $fechaProgramada = isset($datos['fecha_programada']) ? Carbon::parse($datos['fecha_programada']) : null;
        $payload = $datos['payload'] ?? [];
        $idUsuarioCreador = $idUsuario ?? (auth()->check() ? auth()->id() : null);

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
     * captura de errores, estado de ciclo de vida y auditoría con origen PROGRAMADO / SIS.
     */
    public function ejecutarTarea(int|TareaProgramada $tarea): void
    {
        $tareaModel = $tarea instanceof TareaProgramada
            ? $tarea
            : TareaProgramada::findOrFail($tarea);

        $tareaModel->refresh();

        if ($tareaModel->esEjecutada()) {
            Log::channel('sistemas')->info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ya se encuentra EJECUTADA. Operación idempotente.");
            return;
        }

        if ($tareaModel->esCancelada()) {
            Log::channel('sistemas')->info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} se encuentra CANCELADA. Omitiendo.");
            return;
        }

        $affected = DB::table('tareas_programadas')
            ->where('id', $tareaModel->id)
            ->where('estado', TareaProgramada::ESTADO_PENDIENTE)
            ->update([
                'estado'     => TareaProgramada::ESTADO_EN_PROCESO,
                'intentos'   => DB::raw('intentos + 1'),
                'updated_at' => now(),
            ]);

        if ($affected === 0) {
            Log::channel('sistemas')->info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ya no está PENDIENTE o se encuentra en proceso. Omitiendo ejecución concurrente.");
            return;
        }

        $tareaModel->refresh();

        try {
            AuditoriaService::ejecutarComoProgramado(
                function () use ($tareaModel) {
                    $this->despacharAccionDominio($tareaModel);
                },
                $tareaModel->id_usuario_creador
            );

            $tareaModel->marcarEjecutada([
                'mensaje'       => "Tarea {$tareaModel->tipo_tarea} ejecutada exitosamente.",
                'finalizado_en' => now()->toIso8601String(),
            ]);

            Log::channel('sistemas')->info("TareaProgramadaService::ejecutarTarea: Tarea #{$tareaModel->id} ({$tareaModel->tipo_tarea}) ejecutada correctamente.");
        } catch (Throwable $e) {
            $tareaModel->marcarFallida($e, [
                'tipo_tarea' => $tareaModel->tipo_tarea,
                'payload'    => $tareaModel->payload,
            ]);

            Log::channel('sistemas')->error("TareaProgramadaService::ejecutarTarea: Falló tarea #{$tareaModel->id} ({$tareaModel->tipo_tarea}): {$e->getMessage()}", [
                'tarea_id'  => $tareaModel->id,
                'exception' => $e,
            ]);

            throw $e;
        }
    }

    /**
     * Procesa todas las tareas pendientes fuera de ciclo cuya fecha_programada <= now().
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
                Log::channel('sistemas')->warning("TareaProgramadaService::procesarTareasPendientesFueraDeCiclo: Tarea #{$tarea->id} falló durante procesamiento fuera de ciclo: {$e->getMessage()}");
            }
        }

        return $ejecutadas;
    }

    /**
     * Hook de ejecución sincrónica pre-facturación.
     * Se invoca en FacturacionService antes de leer socios activos y recopila incidencias
     * para mostrarlas en la pantalla de Facturación Mensual.
     */
    public function ejecutarTareasPreFacturacion(?string $periodo = null, ?Carbon $fechaFacturacion = null): int
    {
        $this->ultimosErroresPreFacturacion = [];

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
                Log::channel('sistemas')->error("TareaProgramadaService::ejecutarTareasPreFacturacion: Error en tarea pre-facturación #{$tarea->id}: {$e->getMessage()}");
                $this->ultimosErroresPreFacturacion[] = "Tarea pre-facturación #{$tarea->id} ({$tarea->tipo_tarea}): {$e->getMessage()}";
            }
        }

        return $ejecutadas;
    }

    /**
     * Cancela una tarea programada pendiente.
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

    protected function despacharAccionDominio(TareaProgramada $tarea): void
    {
        $payload = $tarea->payload ?? [];
        if (!is_array($payload)) {
            throw new InvalidArgumentException("El payload de la tarea #{$tarea->id} debe ser un arreglo asociativo válido.");
        }

        $actor = $payload['actor'] ?? 'Sistema / Tarea Programada #' . $tarea->id;
        $motivo = (isset($payload['motivo']) && is_string($payload['motivo']) && trim($payload['motivo']) !== '')
            ? trim($payload['motivo'])
            : null;

        switch ($tarea->tipo_tarea) {
            case TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para BAJA_TEMPORAL_SOCIO.");
                }
                $this->socioService->bajaTemporal((int) $idSocio, $motivo ?? 'Baja temporal agendada pre-facturación', $actor);
                break;

            case TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para BAJA_DEFINITIVA_SOCIO.");
                }
                $this->socioService->bajaDefinitiva((int) $idSocio, $motivo ?? 'Baja definitiva agendada pre-facturación', $actor);
                break;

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
                $this->socioService->reactivar((int) $idSocio, array_values(array_unique($claves)), $actor, $motivo);
                break;

            case TareaProgramada::TIPO_BAJA_INTEGRANTE:
                $idIntegrante = $payload['id_integrante'] ?? $payload['integrante_id'] ?? null;
                if (!$idIntegrante) {
                    throw new InvalidArgumentException("Falta 'id_integrante' en el payload para BAJA_INTEGRANTE.");
                }
                $this->integranteService->darDeBaja((int) $idIntegrante, $motivo ?? 'Baja de integrante agendada', $actor);
                break;

            case TareaProgramada::TIPO_REACTIVACION_INTEGRANTE:
                $idIntegrante = $payload['id_integrante'] ?? $payload['integrante_id'] ?? null;
                if (!$idIntegrante) {
                    throw new InvalidArgumentException("Falta 'id_integrante' en el payload para REACTIVACION_INTEGRANTE.");
                }

                $integrante = IntegrantesSocio::withTrashed()->find((int) $idIntegrante);
                if (!$integrante) {
                    throw (new ModelNotFoundException())->setModel(IntegrantesSocio::class, [(int) $idIntegrante]);
                }

                if (!$integrante->trashed()) {
                    throw new LogicException("El integrante #{$integrante->id} ya se encuentra activo.");
                }

                $capacidad = $this->socioService->evaluarCapacidadIntegrantes($integrante->id_socio);
                if (!$capacidad['permitido']) {
                    Log::channel('sistemas')->warning(
                        'TareaProgramadaService: Reactivación de integrante rechazada por configuración de membresías.',
                        [
                            'tarea_id'      => $tarea->id,
                            'id_socio'      => $integrante->id_socio,
                            'id_integrante' => $integrante->id,
                            'motivo'        => $capacidad['motivo'],
                        ]
                    );

                    throw new LogicException(
                        "Tarea #{$tarea->id} (REACTIVACION_INTEGRANTE) - Socio #{$integrante->id_socio} / Integrante #{$integrante->id}: {$capacidad['motivo']}"
                    );
                }

                $this->integranteService->reactivar($integrante, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_CAMBIO_MEMBRESIA:
            case 'CAMBIO_TIPO_MEMBRESIA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveActual = $payload['clave_anterior'] ?? $payload['clave_actual'] ?? $payload['clave_origen'] ?? null;
                $claveNueva = $payload['nueva_clave'] ?? $payload['clave_nueva'] ?? $payload['clave_destino'] ?? null;

                if (!$idSocio || !$claveActual || !$claveNueva) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_actual', 'clave_nueva') para CAMBIO_TIPO_MEMBRESIA.");
                }
                $this->socioService->cambiarMembresia((int) $idSocio, (string) $claveActual, (string) $claveNueva, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;
                $nuevoEstado = $payload['nuevo_estado'] ?? $payload['estado'] ?? null;

                if (!$idSocio || !$claveMembresia || !$nuevoEstado) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_membresia', 'nuevo_estado') para CAMBIO_ESTADO_MEMBRESIA.");
                }
                $this->socioService->cambiarEstadoMembresia((int) $idSocio, (string) $claveMembresia, (string) $nuevoEstado, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_ASIGNACION_MEMBRESIA:
            case 'ASIGNAR_MEMBRESIA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;
                $estado = $payload['estado'] ?? 'MEN';

                if (!$idSocio || !$claveMembresia) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_membresia') para ASIGNAR_MEMBRESIA.");
                }
                $this->socioService->asignarMembresia((int) $idSocio, (string) $claveMembresia, (string) $estado, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_BAJA_MEMBRESIA:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;

                if (!$idSocio || !$claveMembresia) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'clave_membresia') para BAJA_MEMBRESIA.");
                }
                $this->socioService->bajaMembresia((int) $idSocio, (string) $claveMembresia, $motivo ?? 'Baja de membresía agendada', $actor);
                break;

            case TareaProgramada::TIPO_BAJA_CUOTA_FIJA:
                $idsSocioCuota = $this->resolverIdsSocioCuota($payload);
                if (empty($idsSocioCuota)) {
                    throw new InvalidArgumentException("Falta 'id_socio_cuotas' o 'id_socio_cuota' en el payload para BAJA_CUOTA_FIJA.");
                }
                $motivoBaja = $motivo ?? 'Baja de cuota fija agendada';
                $procesados = [];
                DB::transaction(function () use ($idsSocioCuota, $motivoBaja, $actor, &$procesados) {
                    foreach ($idsSocioCuota as $idSc) {
                        $sc = SocioCuota::with(['cuota', 'locker'])->withTrashed()->find((int) $idSc);
                        if (!$sc) {
                            throw (new ModelNotFoundException())->setModel(SocioCuota::class, [(int) $idSc]);
                        }
                        if ($sc->trashed()) {
                            continue;
                        }
                        $this->cuotaService->darDeBajaCuotaFija($sc, $motivoBaja, $actor);
                        $procesados[] = (int) $idSc;
                    }
                });
                Log::channel('sistemas')->info("TareaProgramadaService: BAJA_CUOTA_FIJA #{$tarea->id} procesó cuotas fijas.", [
                    'tarea_id'        => $tarea->id,
                    'ids_solicitados' => $idsSocioCuota,
                    'ids_procesados'  => $procesados,
                ]);
                break;

            case TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA:
            case 'ASIGNAR_CUOTA_FIJA':
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                $idCuota = $payload['id_cuota'] ?? $payload['cuota_id'] ?? null;
                $montoPersonalizado = isset($payload['monto_personalizado']) ? (float) $payload['monto_personalizado'] : null;
                $idLocker = isset($payload['id_locker']) ? (int) $payload['id_locker'] : null;

                if (!$idSocio || !$idCuota) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_socio', 'id_cuota') para ASIGNACION_CUOTA_FIJA.");
                }
                $this->cuotaService->asignarCuotaFija((int) $idSocio, (int) $idCuota, $montoPersonalizado, $idLocker, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA:
            case TareaProgramada::TIPO_ACTUALIZAR_CUOTA:
            case 'ACTUALIZAR_MONTO_CUOTA':
                $idCuota = $payload['id_cuota'] ?? $payload['cuota_id'] ?? $payload['id'] ?? null;
                $nuevoMonto = $payload['nuevo_monto'] ?? $payload['monto'] ?? null;

                if (!$idCuota || $nuevoMonto === null) {
                    throw new InvalidArgumentException("Faltan parámetros requeridos ('id_cuota', 'nuevo_monto') para ACTUALIZAR_MONTO_CUOTA.");
                }
                $this->cuotaService->actualizarMontoCuota((int) $idCuota, (float) $nuevoMonto, $actor, $motivo);
                break;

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
                $this->cuotaService->actualizarMontoPersonalizado((int) $idSocioCuota, $nuevoMonto, $textoConcepto, $posicionTexto, $actor, $motivo);
                break;

            case TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA:
                $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
                if (!$idSocio) {
                    throw new InvalidArgumentException("Falta 'id_socio' en el payload para CAMBIO_ESTADO_FIRMA.");
                }
                $habilitar = filter_var(
                    $payload['habilitar'] ?? $payload['estado_firma'] ?? $payload['firma'] ?? false,
                    FILTER_VALIDATE_BOOLEAN
                );
                $this->socioService->cambiarEstadoFirma((int) $idSocio, $habilitar, $actor, $motivo);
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

        $payload = $datos['payload'] ?? [];
        $tipo = $datos['tipo_tarea'];

        if (in_array($tipo, [TareaProgramada::TIPO_CAMBIO_MEMBRESIA, 'CAMBIO_TIPO_MEMBRESIA'], true)) {
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
            $claveActual = $payload['clave_anterior'] ?? $payload['clave_actual'] ?? $payload['clave_origen'] ?? null;
            $claveNueva = $payload['nueva_clave'] ?? $payload['clave_nueva'] ?? $payload['clave_destino'] ?? null;

            if ($claveActual && $claveNueva && $claveActual === $claveNueva) {
                throw new InvalidArgumentException("La membresía actual y la nueva no pueden ser idénticas ('{$claveActual}').");
            }

            if ($idSocio && $claveActual && $claveNueva) {
                $socio = Socio::find((int) $idSocio);
                if ($socio) {
                    $membresiasSocio = SocioMembresia::where('id_socio', $socio->id)->get();
                    if ($membresiasSocio->isNotEmpty()) {
                        $origen = $membresiasSocio->firstWhere('clave_membresia', (string) $claveActual);
                        if (!$origen) {
                            throw new LogicException("El socio #{$socio->id} no cuenta con la membresía '{$claveActual}'.");
                        }
                        if ($origen->estado === 'ANU') {
                            throw new LogicException("No se puede programar el cambio de la membresía '{$claveActual}' porque está en estado 'ANU' (Anualidad vigente).");
                        }
                        if ($origen->estado === 'CAN') {
                            throw new LogicException("No se puede cambiar la membresía '{$claveActual}' porque está cancelada ('CAN').");
                        }
                        if ($membresiasSocio->contains('clave_membresia', (string) $claveNueva)) {
                            throw new LogicException("El socio #{$socio->id} ya cuenta con la membresía '{$claveNueva}'.");
                        }
                    }
                }
            }
        }

        if ($tipo === TareaProgramada::TIPO_BAJA_MEMBRESIA) {
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
            $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;

            if ($idSocio && $claveMembresia) {
                $membresiaObjetivo = SocioMembresia::where('id_socio', (int) $idSocio)
                    ->where('clave_membresia', (string) $claveMembresia)
                    ->first();

                if ($membresiaObjetivo && $membresiaObjetivo->estado === 'ANU') {
                    throw new LogicException(
                        "No se puede programar la baja de la membresía '{$claveMembresia}' porque se encuentra en estado 'ANU' (Anualidad vigente)."
                    );
                }

                $membresiasActivasRestantes = SocioMembresia::where('id_socio', (int) $idSocio)
                    ->where('estado', '!=', 'CAN')
                    ->where('clave_membresia', '!=', (string) $claveMembresia)
                    ->count();

                if ($membresiasActivasRestantes < 1) {
                    throw new LogicException(
                        "No se puede programar la baja de la membresía '{$claveMembresia}' porque el socio #{$idSocio} solo cuenta con una membresía activa disponible. Esta tarea solo aplica para socios con más de 1 membresía."
                    );
                }
            }
        }

        if (in_array($tipo, [TareaProgramada::TIPO_ASIGNACION_MEMBRESIA, 'ASIGNAR_MEMBRESIA'], true)) {
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
            $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;

            if ($idSocio && $claveMembresia) {
                $yaActiva = SocioMembresia::where('id_socio', (int) $idSocio)
                    ->where('clave_membresia', (string) $claveMembresia)
                    ->where('estado', '!=', 'CAN')
                    ->exists();

                if ($yaActiva) {
                    throw new LogicException(
                        "El socio #{$idSocio} ya cuenta con la membresía activa '{$claveMembresia}'."
                    );
                }
            }
        }

        if ($tipo === TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA) {
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
            $claveMembresia = $payload['clave_membresia'] ?? $payload['clave'] ?? null;
            $nuevoEstado = strtoupper(trim((string) ($payload['nuevo_estado'] ?? $payload['estado'] ?? '')));

            if (!in_array($nuevoEstado, ['MEN', 'INA'], true)) {
                throw new InvalidArgumentException("El nuevo estado de membresía debe ser 'MEN' o 'INA'.");
            }

            if ($idSocio && $claveMembresia) {
                $mb = SocioMembresia::where('id_socio', (int) $idSocio)
                    ->where('clave_membresia', (string) $claveMembresia)
                    ->first();

                if ($mb) {
                    if ($mb->estado === 'ANU') {
                        throw new LogicException("La membresía '{$claveMembresia}' está en estado 'ANU' (Anualidad vigente) y no puede cambiarse a '{$nuevoEstado}'.");
                    }
                    if ($mb->estado === 'CAN') {
                        throw new LogicException("La membresía '{$claveMembresia}' está en estado 'CAN' (Cancelada). Use Reactivación de Socio.");
                    }
                    if ($mb->estado === $nuevoEstado) {
                        throw new LogicException("La membresía '{$claveMembresia}' del socio #{$idSocio} ya se encuentra en estado '{$nuevoEstado}'.");
                    }
                }
            }
        }

        if ($tipo === TareaProgramada::TIPO_REACTIVACION_SOCIO) {
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;
            $claves = $payload['claves_membresias'] ?? $payload['membresias'] ?? [];

            if ($idSocio && empty($claves) && empty($payload['clave_membresia'])) {
                $socio = Socio::withTrashed()->find((int) $idSocio);
                if ($socio && !$socio->trashed()) {
                    $tieneCan = SocioMembresia::where('id_socio', $socio->id)
                        ->where('estado', 'CAN')
                        ->exists();
                    $tieneMembresias = SocioMembresia::where('id_socio', $socio->id)->exists();

                    if ($tieneMembresias && !$tieneCan) {
                        throw new LogicException(
                            "El socio #{$socio->id} ya se encuentra activo y no tiene membresías en estado 'CAN' para reactivar."
                        );
                    }
                }
            }
        }

        if ($tipo === TareaProgramada::TIPO_REACTIVACION_INTEGRANTE) {
            $idIntegrante = $payload['id_integrante'] ?? $payload['integrante_id'] ?? null;
            if ($idIntegrante) {
                $integrante = IntegrantesSocio::withTrashed()->find((int) $idIntegrante);
                if ($integrante) {
                    if (!$integrante->trashed()) {
                        throw new LogicException("El integrante #{$integrante->id} ya se encuentra activo.");
                    }

                    $capacidad = $this->socioService->evaluarCapacidadIntegrantes($integrante->id_socio);
                    if (!$capacidad['permitido']) {
                        throw new LogicException($capacidad['motivo'] ?? 'No está permitido reactivar integrantes para este socio.');
                    }
                }
            }
        }

        if ($tipo === TareaProgramada::TIPO_BAJA_CUOTA_FIJA && !empty($payload)) {
            $idsSocioCuota = $this->resolverIdsSocioCuota($payload);
            $idSocio = $payload['id_socio'] ?? $payload['socio_id'] ?? null;

            foreach ($idsSocioCuota as $idSc) {
                $sc = SocioCuota::find($idSc);
                if (!$sc) {
                    continue;
                }

                if ($idSocio && (int) $sc->id_socio !== (int) $idSocio) {
                    throw new InvalidArgumentException("La cuota fija #{$idSc} no pertenece al socio #{$idSocio}.");
                }

                $cuota = Cuota::find($sc->id_cuota);
                if ($cuota && !empty($cuota->clave_membresia)) {
                    throw new LogicException(
                        "La cuota fija #{$idSc} está vinculada a la membresía '{$cuota->clave_membresia}' y no puede darse de baja como cuota adicional."
                    );
                }
            }
        }

        if (in_array($tipo, [TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA, 'ASIGNAR_CUOTA_FIJA'], true)) {
            $idLocker = $payload['id_locker'] ?? null;
            if (!empty($idLocker)) {
                $locker = Locker::find((int) $idLocker);
                if ($locker && $locker->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                    throw new LogicException(
                        "El locker #{$locker->numero} ({$locker->seccion}) no está disponible para asignación (estado actual: {$locker->estado_actual})."
                    );
                }
            }
        }
    }

    protected function resolverIdsSocioCuota(array $payload): array
    {
        $ids = [];

        if (isset($payload['id_socio_cuotas'])) {
            $rawCuotas = $payload['id_socio_cuotas'];
            if (is_string($rawCuotas)) {
                $decoded = json_decode($rawCuotas, true);
                $rawCuotas = is_array($decoded) ? $decoded : explode(',', $rawCuotas);
            }
            if (is_array($rawCuotas)) {
                foreach ($rawCuotas as $id) {
                    $idInt = (int) $id;
                    if ($idInt > 0) {
                        $ids[] = $idInt;
                    }
                }
            }
        }

        $singleId = $payload['id_socio_cuota'] ?? $payload['socio_cuota_id'] ?? $payload['id'] ?? null;
        if ($singleId) {
            $singleInt = (int) $singleId;
            if ($singleInt > 0) {
                $ids[] = $singleInt;
            }
        }

        return array_values(array_unique($ids));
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
