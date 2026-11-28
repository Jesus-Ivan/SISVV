<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\DetalleAnualidad;
use App\Models\EstadoCuenta;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class FacturacionService
{
    public function __construct(
        protected ?TareaProgramadaService $tareaProgramadaService = null
    ) {
        $this->tareaProgramadaService = $tareaProgramadaService ?? (class_exists(TareaProgramadaService::class) ? app(TareaProgramadaService::class) : null);
    }

    /**
     * Ejecuta el ciclo de facturación mensual optimizado por bloques.
     *
     * @param Carbon|string|null $fecha Fecha de facturación (por defecto hoy)
     * @param int $chunkSize Tamaño de cada lote de socios (por defecto 50)
     * @param int $chunkPauseMicroseconds Microsegundos de pausa entre bloques (ej. 500000 = 500ms)
     * @param callable|null $onChunkProcessed Callback ($procesados, $total, $cargosGenerados, $errores)
     * @return array Resumen del proceso de facturación
     * @throws \Throwable Si el hook crítico de pre-facturación falla
     */
    public function facturar(
        Carbon|string|null $fecha = null,
        int $chunkSize = 50,
        int $chunkPauseMicroseconds = 0,
        ?callable $onChunkProcessed = null,
        ?int $idUsuarioEjecutor = null
    ): array {
        $fechaCarbon = $fecha ? (is_string($fecha) ? Carbon::parse($fecha) : $fecha->copy()) : now();
        $periodo = $fechaCarbon->format('Y-m');

        // 1. Hook sincrónico pre-facturación: ejecutar tareas programadas antes de facturar
        $erroresPreFacturacion = $this->ejecutarHookPreFacturacion($periodo, $fechaCarbon);

        // Fechas delimitadoras optimizadas para aprovechar índices (whereBetween en lugar de whereYear/whereMonth)
        $inicioMes = $fechaCarbon->copy()->startOfMonth()->toDateString();
        $finMes = $fechaCarbon->copy()->endOfMonth()->toDateString();

        $fecha_previa = $fechaCarbon->copy()->day(1)->subMonth();
        $inicioMesPrevio = $fecha_previa->copy()->startOfMonth()->toDateString();
        $finMesPrevio = $fecha_previa->copy()->endOfMonth()->toDateString();

        // 2. Obtención de IDs únicos de socios activos elegibles
        $sociosIds = SocioMembresia::whereNot('estado', 'CAN')
            ->whereNotIn('clave_membresia', ['EVE', 'INT'])
            ->whereHas('socio')
            ->distinct()
            ->pluck('id_socio')
            ->all();

        $totalSocios = count($sociosIds);
        $procesados = 0;
        $cargosGenerados = 0;
        $errores = $erroresPreFacturacion;

        Log::channel('sistemas')->info("FacturacionService: Iniciando facturación mensual periodo {$periodo}. Total socios: {$totalSocios}, Chunk size: {$chunkSize}, Pausa: {$chunkPauseMicroseconds}µs.");

        // 3. Procesamiento por lotes (chunks) de socios
        $chunks = array_chunk($sociosIds, max(1, $chunkSize));

        foreach ($chunks as $chunkIndex => $chunkSocioIds) {
            foreach ($chunkSocioIds as $idSocio) {
                try {
                    $ejecutarProcesarSocio = fn() => $this->procesarSocio(
                        $idSocio,
                        $fechaCarbon,
                        $fecha_previa,
                        $inicioMes,
                        $finMes,
                        $inicioMesPrevio,
                        $finMesPrevio
                    );

                    $cargosSocio = DB::transaction(function () use ($ejecutarProcesarSocio, $idUsuarioEjecutor) {
                        if (!auth()->check()) {
                            return AuditoriaService::ejecutarComoProgramado($ejecutarProcesarSocio, $idUsuarioEjecutor);
                        }

                        return $ejecutarProcesarSocio();
                    }, 2);

                    $cargosGenerados += $cargosSocio;
                } catch (\Throwable $e) {
                    Log::channel('sistemas')->error("FacturacionService: Error procesando socio {$idSocio}: " . $e->getMessage(), [
                        'exception' => $e,
                        'id_socio' => $idSocio,
                    ]);
                    $errores[] = "Socio {$idSocio}: " . $e->getMessage();
                }

                $procesados++;
            }

            // Callback opcional de progreso (por ejemplo para emisión de eventos WebSocket)
            if ($onChunkProcessed) {
                try {
                    $onChunkProcessed($procesados, $totalSocios, $cargosGenerados, $errores);
                } catch (\Throwable $e) {
                    Log::channel('sistemas')->warning("FacturacionService: Error en callback de progreso de chunk: " . $e->getMessage());
                }
            }

            // Pausa deliberada para ceder CPU y conexiones a la API móvil (solo si no es el último bloque)
            if ($chunkPauseMicroseconds > 0 && ($chunkIndex + 1) < count($chunks)) {
                usleep($chunkPauseMicroseconds);
            }
        }

        Log::channel('sistemas')->info("FacturacionService: Facturación mensual completada. Procesados: {$procesados}/{$totalSocios}. Cargos generados: {$cargosGenerados}. Errores: " . count($errores));

        return [
            'success' => empty($errores),
            'periodo' => $periodo,
            'fecha' => $fechaCarbon->toDateString(),
            'total_socios' => $totalSocios,
            'procesados' => $procesados,
            'cargos_generados' => $cargosGenerados,
            'errores' => $errores,
        ];
    }

    /**
     * Ejecuta el hook pre-facturación si el servicio de tareas programadas está disponible
     * y retorna los mensajes de error capturados por tareas individuales fallidas.
     */
    protected function ejecutarHookPreFacturacion(string $periodo, Carbon $fecha): array
    {
        $tareaService = $this->tareaProgramadaService;
        if (!$tareaService && class_exists(TareaProgramadaService::class)) {
            $tareaService = app(TareaProgramadaService::class);
        }

        if ($tareaService) {
            try {
                Log::channel('sistemas')->info("FacturacionService: Ejecutando hook pre-facturación para periodo {$periodo} (Fecha: {$fecha->toDateString()}).");
                $tareasEjecutadas = $tareaService->ejecutarTareasPreFacturacion($periodo, $fecha->copy()->endOfDay());
                $erroresPreFacturacion = method_exists($tareaService, 'obtenerUltimosErroresPreFacturacion')
                    ? (array) $tareaService->obtenerUltimosErroresPreFacturacion()
                    : [];
                Log::channel('sistemas')->info("FacturacionService: Hook pre-facturación completado. Tareas ejecutadas: {$tareasEjecutadas}. Incidencias: " . count($erroresPreFacturacion) . ".");
                return $erroresPreFacturacion;
            } catch (\Throwable $e) {
                Log::channel('sistemas')->error("FacturacionService: Error crítico al ejecutar tareas pre-facturación para periodo {$periodo}: " . $e->getMessage(), [
                    'exception' => $e,
                ]);
                throw new Exception("Error crítico al ejecutar tareas pre-facturación: " . $e->getMessage() . ". El proceso de facturación mensual no se ejecutó para evitar cobros inconsistentes.");
            }
        }

        return [];
    }

    /**
     * Procesa la activación/desactivación de anualidades y genera los cargos de estado de cuenta para un socio.
     * Retorna el número de nuevos cargos creados para ese socio.
     */
    protected function procesarSocio(
        int $idSocio,
        Carbon $fecha,
        Carbon $fecha_previa,
        string $inicioMes,
        string $finMes,
        string $inicioMesPrevio,
        string $finMesPrevio
    ): int {
        // Desactivamos todas las anualidades que vencieron en el mes previo (Caso 3)
        $anualidades_fin = $this->desactivarAnualidades($idSocio, $inicioMesPrevio, $finMesPrevio, $inicioMes, $finMes);

        // Activamos todas las anualidades disponibles en el mes actual (Caso 3)
        $anualidades_inicio = $this->activarAnualidades($idSocio, $inicioMes, $finMes);

        // Verificar cargos fijos y conciliación de transiciones
        $this->verificarCargosFijosMultiple($idSocio, $anualidades_inicio, $anualidades_fin, $inicioMes, $finMes);

        // Registros ya cobrados este mes para este socio usando rango de fechas (aprovecha índice idx_ec_socio_fecha)
        $estado_cuenta = EstadoCuenta::where('id_socio', $idSocio)
            ->whereBetween('fecha', [$inicioMes, $finMes])
            ->whereNotNull('id_cuota')
            ->get()
            ->toArray();

        // Todas las cuotas fijas del socio (aprovecha índice idx_sc_socio)
        $socio_cuotas = SocioCuota::with('cuota')
            ->where('id_socio', $idSocio)
            ->get()
            ->groupBy(['id_cuota', 'monto_personalizado']);

        $estadoGrouped = collect($estado_cuenta)->groupBy(['id_cuota', 'cargo']);
        $cargosCreados = 0;

        foreach ($socio_cuotas as $idCuota => $cuotas) {
            $enEstadoAux = $estadoGrouped->get($idCuota, collect());

            foreach ($cuotas as $monto_personalizado => $rows) {
                $enEstado = $enEstadoAux->get($monto_personalizado ?: $rows[0]->cuota->monto, collect())
                    ->count();

                // Saltar las primeras $enEstado filas (ya cobradas) e iterar las restantes
                foreach ($rows->values()->slice($enEstado) as $sc) {
                    $descripcionBase = $sc->cuota->descripcion . ' ' . $this->getMes($fecha->month) . '-' . $fecha->year;
                    EstadoCuenta::create([
                        'id_cuota' => $sc->id_cuota,
                        'id_socio' => $idSocio,
                        'concepto' => $sc->aplicarTextoConcepto($descripcionBase),
                        'fecha'    => $fecha->toDateString(),
                        'cargo'    => $sc->monto_a_cobrar,
                        'abono'    => 0,
                        'saldo'    => $sc->monto_a_cobrar,
                    ]);
                    $cargosCreados++;
                }
            }
        }

        return $cargosCreados;
    }

    /**
     * Activa todas las anualidades de un socio cuyo fecha_inicio cae en el rango del mes indicado (Caso 3).
     * Utiliza whereBetween para aprovechar el índice idx_anualidades_socio_inicio.
     */
    public function activarAnualidades(int $idSocio, string $inicioMes, string $finMes): Collection
    {
        $anualidades = Anualidad::where('id_socio', $idSocio)
            ->whereBetween('fecha_inicio', [$inicioMes, $finMes])
            ->get();

        foreach ($anualidades as $anualidad) {
            $anualidad->activar();
        }

        return $anualidades;
    }

    /**
     * Activa la primera anualidad del mes (compatibilidad unitaria).
     */
    public function activarAnualidad(int $idSocio, string $inicioMes, string $finMes): ?Anualidad
    {
        return $this->activarAnualidades($idSocio, $inicioMes, $finMes)->first();
    }

    /**
     * Desactiva todas las anualidades de un socio cuyo fecha_fin corresponde al mes previo (Casos 3, 5 y 6).
     * Utiliza whereBetween para aprovechar el índice idx_anualidades_socio_fin.
     */
    public function desactivarAnualidades(
        int $idSocio,
        string $inicioMesPrevio,
        string $finMesPrevio,
        ?string $inicioMesActual = null,
        ?string $finMesActual = null
    ): Collection {
        if (!$inicioMesActual || !$finMesActual) {
            $mesActualCarbon = Carbon::parse($inicioMesPrevio)->addMonth();
            $inicioMesActual = $mesActualCarbon->copy()->startOfMonth()->toDateString();
            $finMesActual = $mesActualCarbon->copy()->endOfMonth()->toDateString();
        }

        $anualidades = Anualidad::where('id_socio', $idSocio)
            ->whereBetween('fecha_fin', [$inicioMesPrevio, $finMesPrevio])
            ->get();

        foreach ($anualidades as $anualidad) {
            $this->desactivarAnualidadIndividual($anualidad, $idSocio, $inicioMesActual, $finMesActual);
        }

        return $anualidades;
    }

    /**
     * Desactiva la primera anualidad vencida del mes previo (compatibilidad unitaria).
     */
    public function desactivarAnualidad(
        int $idSocio,
        string $inicioMesPrevio,
        string $finMesPrevio,
        ?string $inicioMesActual = null,
        ?string $finMesActual = null
    ): ?Anualidad {
        return $this->desactivarAnualidades($idSocio, $inicioMesPrevio, $finMesPrevio, $inicioMesActual, $finMesActual)->first();
    }

    /**
     * Procesa la desactivación segura de una anualidad vencida:
     * - Resuelve anomalías gerenciales (clave_mem_f distinta a socios_membresias) sincronizando y logueando en sistemas.log.
     * - Lanza excepción descriptiva técnica si el socio no tiene ninguna membresía activa ni en ANU.
     * - Protege membresías en ANU si existe otra anualidad vigente para el periodo actual (Caso 6).
     */
    protected function desactivarAnualidadIndividual(
        Anualidad $anualidad,
        int $idSocio,
        string $inicioMesActual,
        string $finMesActual
    ): void {
        if (empty($anualidad->clave_mem_f) || !$anualidad->incluyeMembresiaEnDetalles()) {
            return;
        }

        $socio_membresia = SocioMembresia::where('id_socio', $idSocio)
            ->where('clave_membresia', $anualidad->clave_mem_f)
            ->where('estado', '!=', 'CAN')
            ->first();

        if (!$socio_membresia) {
            // Buscar membresía en ANU o activa actual en socios_membresias (anomalías por cambios gerenciales)
            $socio_membresia = SocioMembresia::where('id_socio', $idSocio)
                ->where('estado', 'ANU')
                ->first()
                ?? SocioMembresia::where('id_socio', $idSocio)
                    ->where('estado', '!=', 'CAN')
                    ->first();

            if (!$socio_membresia) {
                $tieneCanceladas = SocioMembresia::where('id_socio', $idSocio)
                    ->where('estado', 'CAN')
                    ->exists();

                $mensajeError = "Socio {$idSocio} (anualidad #{$anualidad->id}, clave_mem_f '{$anualidad->clave_mem_f}'): no existe registro activo ni en estado 'ANU' en la tabla socios_membresias para sincronizar al finalizar la anualidad"
                    . ($tieneCanceladas ? " (sus membresías registradas figuran canceladas en estado 'CAN')." : " (el socio no cuenta con membresías registradas).");

                Log::channel('sistemas')->error($mensajeError, [
                    'id_socio' => $idSocio,
                    'id_anualidad' => $anualidad->id,
                    'clave_mem_f' => $anualidad->clave_mem_f,
                    'tiene_canceladas' => $tieneCanceladas,
                ]);

                throw new Exception($mensajeError);
            }

            $claveAnterior = $anualidad->clave_mem_f;
            $anualidad->clave_mem_f = $socio_membresia->clave_membresia;
            $anualidad->save();

            Log::channel('sistemas')->warning(
                'Anomalía resuelta al finalizar anualidad: clave_mem_f sincronizada con la membresía real en socios_membresias.',
                [
                    'id_socio' => $idSocio,
                    'id_anualidad' => $anualidad->id,
                    'clave_mem_f_anterior' => $claveAnterior,
                    'clave_mem_f_sincronizada' => $anualidad->clave_mem_f,
                    'estado_membresia_actual' => $socio_membresia->estado,
                ]
            );
        }

        // Caso 6: No degradar a MEN/INA si existe otra anualidad vigente para esta misma membresía en el periodo actual
        $otraAnualidadVigente = Anualidad::where('id_socio', $idSocio)
            ->where('id', '!=', $anualidad->id)
            ->where('clave_mem_f', $socio_membresia->clave_membresia)
            ->where('fecha_inicio', '<=', $finMesActual)
            ->where('fecha_fin', '>=', $inicioMesActual)
            ->get()
            ->contains(fn(Anualidad $otra) => $otra->incluyeMembresiaEnDetalles());

        if ($otraAnualidadVigente) {
            if ($socio_membresia->estado !== 'ANU') {
                $socio_membresia->estado = 'ANU';
                $socio_membresia->save();
            }

            Log::channel('sistemas')->info(
                'Desactivación protegida (Caso 6): se mantiene membresía en ANU por coexistencia de otra anualidad vigente.',
                [
                    'id_socio' => $idSocio,
                    'id_anualidad_fin' => $anualidad->id,
                    'clave_membresia' => $socio_membresia->clave_membresia,
                ]
            );

            return;
        }

        $estadoPrevio = $socio_membresia->estado;
        $socio_membresia->estado = $anualidad->estado_mem_f;
        $socio_membresia->save();

        app(AuditoriaService::class)->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_DESACTIVACION_ANUALIDAD,
            entidadTipo: 'Anualidad',
            entidadId: $anualidad->id,
            idSocio: $idSocio,
            datosAnteriores: [
                'clave_membresia' => $socio_membresia->clave_membresia,
                'estado'          => $estadoPrevio,
            ],
            datosNuevos: [
                'clave_membresia' => $socio_membresia->clave_membresia,
                'estado'          => $anualidad->estado_mem_f,
            ],
            descripcion: "Finalización de anualidad #{$anualidad->id}: membresía {$socio_membresia->clave_membresia} pasa a {$anualidad->estado_mem_f}"
        );
    }

    /**
     * Revisa transiciones de cuotas entre múltiples anualidades y cuotas mensuales regulares (Caso 3).
     */
    public function verificarCargosFijosMultiple(
        int $idSocio,
        Collection $anualidades_inicio,
        Collection $anualidades_fin,
        ?string $inicioMes = null,
        ?string $finMes = null
    ): void {
        if ($anualidades_fin->isNotEmpty() && $anualidades_inicio->isEmpty()) {
            // CASO 2: Anualidad(es) terminaron y el socio no renovó en este mes.
            // Si coexiste alguna otra anualidad ya vigente en el periodo actual (Caso 6), omitir esos conceptos.
            $conceptosActivos = ['membresias' => [], 'lockers' => [], 'resguardos' => 0];
            if ($inicioMes && $finMes) {
                $solapadas = Anualidad::where('id_socio', $idSocio)
                    ->whereNotIn('id', $anualidades_fin->pluck('id'))
                    ->where('fecha_inicio', '<=', $finMes)
                    ->where('fecha_fin', '>=', $inicioMes)
                    ->get();
                $conceptosActivos = $this->extraerConceptosCubiertos($solapadas);
            }

            $resguardosDisponibles = $conceptosActivos['resguardos'];
            foreach ($anualidades_fin as $anualidad_fin) {
                $yaCubiertaMembresia = !empty($anualidad_fin->clave_mem_f)
                    && in_array($anualidad_fin->clave_mem_f, $conceptosActivos['membresias'], true);

                $omitidos = $this->generarCargosDesdeAnualidadVencida(
                    $anualidad_fin,
                    $idSocio,
                    !$yaCubiertaMembresia,
                    $conceptosActivos['lockers'],
                    $resguardosDisponibles
                );
                $resguardosDisponibles = max(0, $resguardosDisponibles - $omitidos);
            }
        } elseif ($anualidades_fin->isEmpty() && $anualidades_inicio->isNotEmpty()) {
            // CASO 1: Socio sin anualidad vencida que inicia una o más anualidades (orden seguro: Caso 8).
            foreach ($anualidades_inicio as $anualidad_inicio) {
                $this->vincularLockersMensualesAAnualidad($idSocio, $anualidad_inicio);
                $this->eliminarCargosAnteriores($idSocio, $anualidad_inicio->clave_mem_f, $anualidad_inicio);
            }
        } elseif ($anualidades_fin->isNotEmpty() && $anualidades_inicio->isNotEmpty()) {
            // CASO 3: Renovación total o parcial (soporta múltiples anualidades y resguardos).
            $this->procesarRenovacionesMultiples($idSocio, $anualidades_fin, $anualidades_inicio);
        }
    }

    /**
     * Revisa transiciones de cuotas entre anualidades y cuotas mensuales regulares (compatibilidad unitaria).
     */
    public function verificarCargosFijos(int $idSocio, ?Anualidad $anualidad_inicio, ?Anualidad $anualidad_fin): void
    {
        $this->verificarCargosFijosMultiple(
            $idSocio,
            collect(array_filter([$anualidad_inicio])),
            collect(array_filter([$anualidad_fin]))
        );
    }

    /**
     * Vincula lockers mensuales huérfanos a los detalles anuales sin locker asignado.
     */
    public function vincularLockersMensualesAAnualidad(int $idSocio, Anualidad $anualidad_inicio): void
    {
        $anualidad_inicio->vincularLockersMensuales();
    }

    /**
     * Procesa la renovación de una anualidad individual transfiriendo lockers y descontando renovaciones (compatibilidad unitaria).
     */
    public function procesarRenovacionAnualidad(int $idSocio, Anualidad $anualidad_fin, Anualidad $anualidad_inicio): void
    {
        $this->procesarRenovacionesMultiples($idSocio, collect([$anualidad_fin]), collect([$anualidad_inicio]));
    }

    /**
     * Procesa renovaciones totales o parciales entre colecciones de anualidades que vencen e inician.
     */
    protected function procesarRenovacionesMultiples(int $idSocio, Collection $anualidades_fin, Collection $anualidades_inicio): void
    {
        $lockersUsadosEnInicio = DetalleAnualidad::whereIn('id_anualidad', $anualidades_inicio->pluck('id'))
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->pluck('id_locker')
            ->filter()
            ->values()
            ->all();

        $detallesFinLockers = DetalleAnualidad::whereIn('id_anualidad', $anualidades_fin->pluck('id'))
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get()
            ->filter(fn($df) => !in_array($df->id_locker, $lockersUsadosEnInicio))
            ->values();

        foreach ($anualidades_inicio as $anualidad_inicio) {
            $detallesInicioSinLocker = DetalleAnualidad::where('id_anualidad', $anualidad_inicio->id)
                ->whereNull('id_locker')
                ->whereHas('cuota', function ($q) {
                    $q->where('descripcion', 'like', '%LOCKER%')
                        ->orWhere('tipo', 'like', '%LOC%');
                })
                ->get();

            // 1. Heredar id_locker de las anualidades previas que finalizan si vinieron sin asignar
            foreach ($detallesInicioSinLocker as $di) {
                $heredado = $detallesFinLockers->shift();
                if ($heredado) {
                    $di->id_locker = $heredado->id_locker;
                    $di->save();
                    $lockersUsadosEnInicio[] = $heredado->id_locker;
                }
            }

            // 2. Salvaguarda previa al borrado: vincular lockers mensuales huérfanos en socios_cuotas (Caso 8)
            $this->vincularLockersMensualesAAnualidad($idSocio, $anualidad_inicio);

            // 3. Eliminar cargos anteriores de forma determinista por cuotas_fijas_eliminar + salvaguardas
            $this->eliminarCargosAnteriores($idSocio, $anualidad_inicio->clave_mem_f, $anualidad_inicio);
        }

        // Recalcular conceptos cubiertos en las anualidades que inician (membresías, lockers y resguardos)
        $conceptosCubiertos = $this->extraerConceptosCubiertos($anualidades_inicio);
        $clavesMembresiaRenovadas = $conceptosCubiertos['membresias'];
        $lockersRenovados = $conceptosCubiertos['lockers'];
        $resguardosRenovadosDisponibles = $conceptosCubiertos['resguardos'];

        // Convertir a mensual únicamente lo NO renovado de cada anualidad vencida
        foreach ($anualidades_fin as $anualidad_fin) {
            $tieneMembresiaEnInicio = !empty($anualidad_fin->clave_mem_f)
                && in_array($anualidad_fin->clave_mem_f, $clavesMembresiaRenovadas, true);

            $omitidos = $this->generarCargosDesdeAnualidadVencida(
                $anualidad_fin,
                $idSocio,
                !$tieneMembresiaEnInicio,
                $lockersRenovados,
                $resguardosRenovadosDisponibles
            );

            $resguardosRenovadosDisponibles = max(0, $resguardosRenovadosDisponibles - $omitidos);
        }
    }

    /**
     * Extrae membresías, lockers y cantidad de resguardos cubiertos por una colección de anualidades.
     */
    protected function extraerConceptosCubiertos(Collection $anualidades): array
    {
        if ($anualidades->isEmpty()) {
            return ['membresias' => [], 'lockers' => [], 'resguardos' => 0];
        }

        $detallesTodos = DetalleAnualidad::with('cuota')
            ->whereIn('id_anualidad', $anualidades->pluck('id'))
            ->get();

        $clavesMembresia = [];
        foreach ($anualidades as $anualidad) {
            if ($anualidad->incluyeMembresiaEnDetalles() && !empty($anualidad->clave_mem_f)) {
                $clavesMembresia[] = $anualidad->clave_mem_f;
            }
        }
        foreach ($detallesTodos as $detalle) {
            if ($detalle->cuota && !empty($detalle->cuota->clave_membresia)) {
                $clavesMembresia[] = $detalle->cuota->clave_membresia;
            }
        }

        $lockers = $detallesTodos
            ->filter(fn($d) => !empty($d->id_locker) && $d->cuota && $this->esCuotaLocker($d->cuota))
            ->pluck('id_locker')
            ->filter()
            ->unique()
            ->values()
            ->all();

        $resguardos = $detallesTodos
            ->filter(fn($d) => $d->cuota && $this->esCuotaResguardo($d->cuota))
            ->count();

        return [
            'membresias' => array_values(array_unique($clavesMembresia)),
            'lockers'    => $lockers,
            'resguardos' => $resguardos,
        ];
    }

    /**
     * Elimina de 'socios_cuotas' las cuotas fijas marcadas en cuotas_fijas_eliminar y ejecuta
     * las salvaguardas por membresía/lockers anualizados.
     */
    public function eliminarCargosAnteriores(int $idSocio, ?string $clave_membresia, ?Anualidad $anualidad = null): void
    {
        if ($anualidad) {
            $anualidad->eliminarCuotasFijasYSalvaguarda('FacturacionService::eliminarCargosAnteriores');
            return;
        }

        if (!empty($clave_membresia)) {
            $cuotasSobrantes = SocioCuota::where('id_socio', $idSocio)
                ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $clave_membresia))
                ->get();

            if ($cuotasSobrantes->isNotEmpty()) {
                $idsSobrantes = $cuotasSobrantes->pluck('id')->all();
                app(CuotaService::class)->darDeBajaCuotasEnCascada(
                    $cuotasSobrantes->load('cuota'),
                    "[Cascada automática - salvaguarda facturación anualidad] Eliminación de cuota mensual de membresía {$clave_membresia}",
                    liberarLocker: false
                );

                Log::channel('sistemas')->warning(
                    'Salvaguarda de anualidad activada (FacturacionService::eliminarCargosAnteriores): eliminada cuota fija mensual de membresía.',
                    [
                        'id_socio' => $idSocio,
                        'clave_membresia' => $clave_membresia,
                        'socio_cuota_ids' => $idsSobrantes,
                    ]
                );
            }
        }
    }

    /**
     * Crea los nuevos cargos fijos en 'socios_cuotas' a partir de una anualidad vencida.
     */
    public function crearCargosNuevos(
        Anualidad $anualidad_fin,
        int $idSocio,
        bool $enable_mensualidad = true,
        array $skipLockerIds = [],
        int $skipResguardosCount = 0
    ): void {
        $this->generarCargosDesdeAnualidadVencida(
            $anualidad_fin,
            $idSocio,
            $enable_mensualidad,
            $skipLockerIds,
            $skipResguardosCount
        );
    }

    /**
     * Implementación interna de conversión de conceptos vencidos a cuotas mensuales,
     * retornando la cantidad de resguardos omitidos por haberse renovado.
     */
    protected function generarCargosDesdeAnualidadVencida(
        Anualidad $anualidad_fin,
        int $idSocio,
        bool $enable_mensualidad = true,
        array $skipLockerIds = [],
        int $skipResguardosCount = 0
    ): int {
        $detalles_anualidad = DetalleAnualidad::with('cuota')
            ->where('id_anualidad', $anualidad_fin->id)
            ->get();

        $membershipCreada = false;
        $resguardosRestantesOmitir = max(0, $skipResguardosCount);
        $resguardosOmitidos = 0;

        foreach ($detalles_anualidad as $detalle) {
            $cuota_org = $detalle->cuota ?? Cuota::find($detalle->id_cuota);
            if (!$cuota_org) {
                continue;
            }

            $cuota_nueva = null;
            $esMembresia = !empty($cuota_org->clave_membresia);
            $esLocker = $this->esCuotaLocker($cuota_org);
            $esResguardo = $this->esCuotaResguardo($cuota_org);

            if ($esMembresia) {
                if (!$enable_mensualidad || $membershipCreada) {
                    continue;
                }

                if (!in_array($anualidad_fin->estado_mem_f, ['MEN', 'INA'], true)) {
                    continue;
                }

                // Utilizar siempre clave_mem_f sincronizada (resuelve anomalías tipo Socio 34/1006/6753)
                $claveObjetivo = $anualidad_fin->clave_mem_f ?: $cuota_org->clave_membresia;

                $membresiaActual = SocioMembresia::where('id_socio', $idSocio)
                    ->where('clave_membresia', $claveObjetivo)
                    ->first();

                if ($membresiaActual && !in_array($membresiaActual->estado, ['MEN', 'INA'], true)) {
                    continue;
                }

                $yaExisteCuotaMembresia = SocioCuota::where('id_socio', $idSocio)
                    ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $claveObjetivo))
                    ->exists();

                if ($yaExisteCuotaMembresia) {
                    $membershipCreada = true;
                    continue;
                }

                $cuota_nueva = Cuota::where([
                    ['clave_membresia', '=', $claveObjetivo],
                    ['tipo', '=', 'MEN'],
                ])->first();

                if ($cuota_nueva) {
                    $membershipCreada = true;
                }
            } elseif ($esLocker) {
                if ($detalle->id_locker && in_array($detalle->id_locker, $skipLockerIds)) {
                    continue;
                }

                if ($detalle->id_locker) {
                    $lockerVigente = Locker::where('id_locker', $detalle->id_locker)
                        ->where('id_socio_actual', $idSocio)
                        ->where('estado_actual', LockersConstants::ENUM_ESTADO_LOCKER[1])
                        ->exists();

                    if (!$lockerVigente) {
                        Log::channel('sistemas')->info(
                            'Omitida conversión mensual de locker al vencer anualidad: el casillero ya no está asignado al socio.',
                            [
                                'id_socio' => $idSocio,
                                'id_anualidad' => $anualidad_fin->id,
                                'id_locker' => $detalle->id_locker,
                            ]
                        );
                        continue;
                    }

                    if (SocioCuota::where('id_socio', $idSocio)->where('id_locker', $detalle->id_locker)->exists()) {
                        continue;
                    }
                }

                $cuota_nueva = Cuota::where('descripcion', 'like', '%LOCKER%')
                    ->where('tipo', 'like', '%MEN%')
                    ->first()
                    ?? Cuota::where([
                        ['tipo', 'like', '%LOC%'],
                        ['tipo', 'like', '%MEN%'],
                    ])->first();
            } elseif ($esResguardo) {
                if ($resguardosRestantesOmitir > 0) {
                    $resguardosRestantesOmitir--;
                    $resguardosOmitidos++;
                    continue;
                }

                $cuota_nueva = Cuota::where([
                    ['tipo', 'like', '%RES%'],
                    ['tipo', 'like', '%MEN%'],
                ])->first()
                    ?? Cuota::where('descripcion', 'like', '%RESGUARDO%')
                        ->where('tipo', 'like', '%MEN%')
                        ->first();
            }

            if ($cuota_nueva) {
                $socioCuotaCreada = SocioCuota::create([
                    'id_socio'  => $idSocio,
                    'id_cuota'  => $cuota_nueva->id,
                    'id_locker' => $esLocker ? $detalle->id_locker : null,
                ]);

                app(CuotaService::class)->registrarAuditoriaAsignacionCascada(
                    $socioCuotaCreada,
                    "[Cascada automática - vencimiento de anualidad #{$anualidad_fin->id}] Conversión a cuota mensual: {$cuota_nueva->descripcion}"
                );
            }
        }

        return $resguardosOmitidos;
    }

    protected function esCuotaLocker(Cuota $cuota): bool
    {
        return empty($cuota->clave_membresia)
            && (bool) (preg_match('/LOC/i', (string) $cuota->tipo) || preg_match('/LOCKER/i', (string) $cuota->descripcion));
    }

    protected function esCuotaResguardo(Cuota $cuota): bool
    {
        return empty($cuota->clave_membresia)
            && !$this->esCuotaLocker($cuota)
            && (bool) (preg_match('/RES/i', (string) $cuota->tipo) || preg_match('/RESGUARDO/i', (string) $cuota->descripcion));
    }

    /**
     * Mapea el número de mes al nombre en mayúsculas en español (idéntico al controlador legacy).
     */
    public function getMes(int $mes): string
    {
        return match ($mes) {
            1 => 'ENERO',
            2 => 'FEBRERO',
            3 => 'MARZO',
            4 => 'ABRIL',
            5 => 'MAYO',
            6 => 'JUNIO',
            7 => 'JULIO',
            8 => 'AGO',
            9 => 'SEPTIEMBRE',
            10 => 'OCTUBRE',
            11 => 'NOVIEMBRE',
            12 => 'DICIEMBRE',
            default => 'error',
        };
    }

    /**
     * Genera la cadena de respuesta idéntica a la que producía CargosController
     * para asegurar 100% de compatibilidad hacia atrás en pruebas automatizadas existentes.
     */
    public function formatearRespuestaLegacy(array $resultado): string
    {
        if (!empty($resultado['errores'])) {
            return "Proceso completado con " . count($resultado['errores']) . " error(es), revisar storage/logs/sistemas.log:\n" . implode("\n", $resultado['errores']);
        }

        return 'todo bien, vuelve atras ;D';
    }
}
