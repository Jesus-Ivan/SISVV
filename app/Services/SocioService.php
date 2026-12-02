<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use LogicException;

class SocioService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null,
        protected ?LockerService $lockerService = null,
        protected ?IntegranteService $integranteService = null,
        protected ?CuotaService $cuotaService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
        $this->lockerService = $lockerService ?? app(LockerService::class);
        $this->integranteService = $integranteService ?? app(IntegranteService::class);
        $this->cuotaService = $cuotaService ?? app(CuotaService::class);
    }

    /**
     * Registra un nuevo socio junto con sus membresías iniciales, cuotas recurrentes e integrantes.
     * Garantiza el alta en socios_membresias para todas las claves seleccionadas (incluso sin cuota MEN)
     * y emite el registro de auditoría ALTA_SOCIO.
     */
    public function registrarSocio(
        array $datosSocio,
        array $clavesMembresias,
        array $integrantes = [],
        ?string $actor = null
    ): Socio {
        $claves = array_values(array_unique(array_filter(array_map(
            fn($c) => trim((string) $c),
            $clavesMembresias
        ))));

        if (empty($claves)) {
            throw new InvalidArgumentException('Selecciona al menos una membresía para registrar al socio.');
        }

        return DB::transaction(function () use ($datosSocio, $claves, $integrantes, $actor) {
            $socio = Socio::create($datosSocio);

            foreach ($claves as $clave) {
                SocioMembresia::create([
                    'id_socio'        => $socio->id,
                    'clave_membresia' => $clave,
                    'estado'          => 'MEN',
                ]);

                $cuota = $this->resolverCuotaRecurrenteParaMembresia($clave, 'MEN');
                if ($cuota) {
                    $this->crearCuotaMembresia(
                        $socio->id,
                        $cuota->id,
                        "[Cascada automática - alta de socio] Cuota inicial de membresía {$clave}",
                        $actor
                    );
                }
            }

            foreach ($integrantes as $integrante) {
                $this->integranteService->registrar($socio, $integrante, $actor);
            }

            $nombreCompleto = $this->obtenerNombreCompleto($socio);

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ALTA_SOCIO,
                entidadTipo: 'Socio',
                entidadId: $socio->id,
                idSocio: $socio->id,
                socioNombre: $nombreCompleto,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: null,
                datosNuevos: [
                    'id'                => $socio->id,
                    'nombre'            => $nombreCompleto,
                    'membresias'        => $claves,
                    'total_integrantes' => count($integrantes),
                ],
                descripcion: "Alta de nuevo socio: {$nombreCompleto}"
            );

            return $socio->fresh();
        });
    }

    /**
     * Da de baja temporal al socio (idempotente):
     * - Conserva únicamente la membresía de mayor costo en estado 'CAN' y elimina el resto.
     * - Libera casilleros asignados vía LockerService::bajaLocker.
     * - Elimina TODAS las cuotas fijas activas en socios_cuotas (membresías, lockers y adicionales).
     * - Registra auditoría BAJA_TEMPORAL_MEMBRESIA.
     * - Evalúa integrantes según la membresía remanente de mayor costo.
     */
    public function bajaTemporal(
        int|Socio $socio,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        DB::transaction(function () use ($socioModel, $motivo, $actor) {
            $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');

            // 1. Snapshot de membresías y cuotas previas
            $membresiasPrevias = SocioMembresia::where('id_socio', $socioModel->id)->get();
            $cuotasPrevias = SocioCuota::with('cuota')
                ->where('id_socio', $socioModel->id)
                ->get()
                ->map(fn($sc) => [
                    'id'                => $sc->id,
                    'id_cuota'          => $sc->id_cuota,
                    'descripcion_cuota' => $sc->cuota?->descripcion,
                    'id_locker'         => $sc->id_locker,
                ])
                ->toArray();

            $datosAnteriores = [
                'membresias' => $membresiasPrevias->map(fn($m) => [
                    'clave_membresia' => $m->clave_membresia,
                    'estado'          => $m->estado,
                ])->toArray(),
                'cuotas' => $cuotasPrevias,
            ];

            // 2. Dejar únicamente la membresía de mayor costo en estado 'CAN', eliminar y auditar el resto
            $claveMayorCosto = $this->obtenerMembresiaMayorCosto($socioModel->id, $membresiasPrevias);
            $motivoOrigen = ($motivo !== null && trim($motivo) !== '') ? trim($motivo) : null;

            if ($claveMayorCosto) {
                $membresiasSecundarias = SocioMembresia::where('id_socio', $socioModel->id)
                    ->where('clave_membresia', '!=', $claveMayorCosto)
                    ->get();

                if ($membresiasSecundarias->isNotEmpty()) {
                    SocioMembresia::where('id_socio', $socioModel->id)
                        ->where('clave_membresia', '!=', $claveMayorCosto)
                        ->delete();

                    foreach ($membresiasSecundarias as $mbSec) {
                        $descMbSec = $motivoOrigen
                            ? "[Cascada automática - baja temporal] Baja de membresía secundaria {$mbSec->clave_membresia}. Motivo origen: {$motivoOrigen}"
                            : "[Cascada automática - baja temporal] Baja de membresía secundaria {$mbSec->clave_membresia}";

                        $this->auditoriaService->registrarMovimiento(
                            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
                            entidadTipo: 'SocioMembresia',
                            entidadId: $mbSec->clave_membresia,
                            idSocio: $socioModel->id,
                            socioNombre: $this->obtenerNombreCompleto($socioModel),
                            idUsuario: auth()->id() ?? null,
                            usuarioNombre: $actor,
                            datosAnteriores: [
                                'clave_membresia' => $mbSec->clave_membresia,
                                'estado'          => $mbSec->estado,
                            ],
                            datosNuevos: null,
                            descripcion: $descMbSec
                        );
                    }
                }

                SocioMembresia::updateOrCreate(
                    ['id_socio' => $socioModel->id, 'clave_membresia' => $claveMayorCosto],
                    ['estado' => 'CAN']
                );
            } else {
                SocioMembresia::where('id_socio', $socioModel->id)->update(['estado' => 'CAN']);
            }

            // 3. Liberar casilleros del socio (audita BAJA_LOCKER y BAJA_CUOTA_FIJA de su cuota ligada)
            $this->liberarLockersDeSocio($socioModel->id, $nombreActor, $motivo ?? 'Baja temporal del socio');

            // 4. Eliminar y auditar TODAS las cuotas fijas restantes del socio en socios_cuotas
            // (membresías, lockers sin id_locker y cuotas adicionales como resguardo de carrito)
            $cuotasRestantes = SocioCuota::with('cuota')
                ->where('id_socio', $socioModel->id)
                ->get();

            if ($cuotasRestantes->isNotEmpty()) {
                $motivoCuotas = $motivoOrigen
                    ? "[Cascada automática - baja temporal] Motivo origen: {$motivoOrigen}"
                    : '[Cascada automática - baja temporal] Eliminación de cuota fija por baja temporal del socio';

                $this->cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasRestantes,
                    $motivoCuotas,
                    $actor,
                    liberarLocker: false
                );
            }

            // 5. Registrar en bitácora de auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: ['estado' => 'CAN', 'clave_membresia' => $claveMayorCosto],
                descripcion: $motivo ?? 'Baja temporal de membresía(s) del socio'
            );

            // 6. Verificar si la membresía remanente (de mayor costo) es individual para dar de baja integrantes
            $this->sincronizarIntegrantesSegunMembresiasActivas($socioModel, $nombreActor, $motivo, true);
        });
    }

    /**
     * Da de baja definitiva al socio (Regla Q1):
     * - Conserva intactas socios_membresias (en su estado original), integrantes_socios y cuotas no-locker.
     * - Libera casilleros asignados vía LockerService::bajaLocker.
     * - Elimina únicamente de socios_cuotas las cuotas de casillero (con y sin id_locker).
     * - Ejecuta soft delete únicamente sobre el modelo Socio.
     * - Registra auditoría BAJA_DEFINITIVA_SOCIO.
     */
    public function bajaDefinitiva(
        int|Socio $socio,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        if ($socioModel->trashed()) {
            throw new LogicException("El socio #{$socioModel->id} ya se encuentra dado de baja definitiva.");
        }

        DB::transaction(function () use ($socioModel, $motivo, $actor) {
            $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');

            $membresiasConservadas = SocioMembresia::where('id_socio', $socioModel->id)
                ->get(['clave_membresia', 'estado'])
                ->map(fn($m) => [
                    'clave_membresia' => $m->clave_membresia,
                    'estado'          => $m->estado,
                ])
                ->toArray();

            // Snapshot de IDs de cuotas de locker antes de liberar casilleros físicos
            $idsCuotasLockerPrevias = SocioCuota::where('id_socio', $socioModel->id)
                ->where(function ($q) {
                    $q->whereNotNull('id_locker')
                        ->orWhereHas('cuota', function ($c) {
                            $c->where('descripcion', 'like', '%LOCKER%')
                                ->orWhere('tipo', 'like', '%LOC%');
                        });
                })
                ->pluck('id')
                ->all();

            // 1. Liberar casilleros asignados al socio (audita BAJA_LOCKER y BAJA_CUOTA_FIJA de su cuota ligada)
            $this->liberarLockersDeSocio($socioModel->id, $nombreActor, $motivo ?? 'Baja definitiva del socio');

            // 2. Eliminar y auditar de socios_cuotas las cuotas de casillero restantes (p. ej. sin id_locker)
            $cuotasLockerRestantes = SocioCuota::with('cuota')
                ->where('id_socio', $socioModel->id)
                ->where(function ($q) {
                    $q->whereNotNull('id_locker')
                        ->orWhereHas('cuota', function ($c) {
                            $c->where('descripcion', 'like', '%LOCKER%')
                                ->orWhere('tipo', 'like', '%LOC%');
                        });
                })
                ->get();

            if ($cuotasLockerRestantes->isNotEmpty()) {
                $motivoOrigen = ($motivo !== null && trim($motivo) !== '') ? trim($motivo) : null;
                $motivoCuotas = $motivoOrigen
                    ? "[Cascada automática - baja definitiva] Motivo origen: {$motivoOrigen}"
                    : '[Cascada automática - baja definitiva] Eliminación de cuota de casillero por baja definitiva del socio';

                $this->cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasLockerRestantes,
                    $motivoCuotas,
                    $actor,
                    liberarLocker: false
                );
            }

            $idsCuotasLockerEliminadas = $idsCuotasLockerPrevias;

            // 3. Ejecutar soft delete únicamente del socio
            $socioModel->delete();

            // 4. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: [
                    'deleted_at' => null,
                    'membresias' => $membresiasConservadas,
                ],
                datosNuevos: [
                    'deleted_at'               => now()->toDateTimeString(),
                    'cuotas_locker_eliminadas' => $idsCuotasLockerEliminadas,
                ],
                descripcion: $motivo ?? 'Baja definitiva del socio'
            );
        });
    }

    /**
     * Reactiva a un socio en baja temporal o eliminado suavemente:
     * - Restaura socio si estaba soft-deleted.
     * - Protege estados 'ANU' e 'INA': cuando no se especifican claves, solo convierte 'CAN' -> 'MEN'.
     * - Crea cuota mensual recurrente excluyendo cuotas de anualidad ('%ANU%').
     * - Registra auditoría REACTIVACION_SOCIO.
     */
    public function reactivar(
        int|Socio $socio,
        array $clavesMembresias = [],
        ?string $actor = null,
        ?string $motivo = null
    ): Socio {
        $socioModel = $this->resolverSocio($socio, allowTrashed: true);

        return DB::transaction(function () use ($socioModel, $clavesMembresias, $actor, $motivo) {
            $estabaEliminado = $socioModel->trashed();
            $deletedAtPrevio = $estabaEliminado ? $socioModel->deleted_at?->toDateTimeString() : null;

            $membresiasActuales = SocioMembresia::where('id_socio', $socioModel->id)->get();
            $membresiasPrevias = $membresiasActuales
                ->map(fn($m) => [
                    'clave_membresia' => $m->clave_membresia,
                    'estado'          => $m->estado,
                ])
                ->values()
                ->toArray();

            $tieneCanceladas = $membresiasActuales->contains(fn($m) => $m->estado === 'CAN');

            if (!$estabaEliminado && empty($clavesMembresias) && !$tieneCanceladas) {
                throw new LogicException(
                    "El socio #{$socioModel->id} ya se encuentra activo y no tiene membresías en estado 'CAN' para reactivar."
                );
            }

            // 1. Restaurar socio si estaba eliminado suavemente
            if ($estabaEliminado) {
                $socioModel->restore();
            }

            // 2. Reactivar o asignar membresías respetando estados ANU/INA
            if (!empty($clavesMembresias)) {
                $mapaDestino = [];
                foreach ($clavesMembresias as $k => $v) {
                    if (is_string($k) && in_array(strtoupper(trim((string) $v)), ['MEN', 'INA', 'ANU'], true)) {
                        $clave = trim($k);
                        $estadoDest = strtoupper(trim((string) $v));
                    } else {
                        $clave = trim((string) $v);
                        $estadoDest = 'MEN';
                    }
                    if ($clave !== '') {
                        $mapaDestino[$clave] = $estadoDest;
                    }
                }

                if (!empty($mapaDestino)) {
                    // Limpiar membresías CAN previas que fueron sustituidas al reactivar
                    SocioMembresia::where('id_socio', $socioModel->id)
                        ->where('estado', 'CAN')
                        ->whereNotIn('clave_membresia', array_keys($mapaDestino))
                        ->delete();

                    foreach ($mapaDestino as $clave => $estadoDest) {
                        $existente = SocioMembresia::where('id_socio', $socioModel->id)
                            ->where('clave_membresia', $clave)
                            ->first();

                        if ($existente && $existente->estado === 'ANU') {
                            continue;
                        }

                        SocioMembresia::updateOrCreate(
                            ['id_socio' => $socioModel->id, 'clave_membresia' => $clave],
                            ['estado' => $estadoDest]
                        );

                        $cuotaRecurrente = $this->resolverCuotaRecurrenteParaMembresia($clave, $estadoDest);
                        if ($cuotaRecurrente) {
                            $this->crearCuotaMembresia(
                                $socioModel->id,
                                $cuotaRecurrente->id,
                                "[Cascada automática - reactivación de socio] Cuota recurrente de membresía {$clave}",
                                $actor
                            );
                        }
                    }
                }
            } else {
                foreach ($membresiasActuales as $mb) {
                    if ($mb->estado === 'ANU') {
                        // Nunca degradar anualidades activas ni crear cuota mensual
                        continue;
                    }

                    $estadoObjetivo = $mb->estado === 'CAN' ? 'MEN' : $mb->estado;

                    if ($mb->estado === 'CAN') {
                        $mb->update(['estado' => 'MEN']);
                    }

                    $cuotaRecurrente = $this->resolverCuotaRecurrenteParaMembresia($mb->clave_membresia, $estadoObjetivo);
                    if ($cuotaRecurrente) {
                        $this->crearCuotaMembresia(
                            $socioModel->id,
                            $cuotaRecurrente->id,
                            "[Cascada automática - reactivación de socio] Cuota recurrente de membresía {$mb->clave_membresia}",
                            $actor
                        );
                    }
                }
            }

            $membresiasFinales = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('estado', '!=', 'CAN')
                ->get();

            $estadosUnicos = $membresiasFinales->pluck('estado')->unique()->values()->toArray();
            $estadoResumen = count($estadosUnicos) === 1
                ? $estadosUnicos[0]
                : (empty($estadosUnicos) ? 'MEN' : 'MIXTO');

            // 3. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: [
                    'membresias' => $membresiasPrevias,
                    'deleted_at' => $deletedAtPrevio,
                ],
                datosNuevos: [
                    'membresias'         => $membresiasFinales->pluck('clave_membresia')->values()->toArray(),
                    'membresias_detalle' => $membresiasFinales->map(fn($m) => [
                        'clave_membresia' => $m->clave_membresia,
                        'estado'          => $m->estado,
                    ])->values()->toArray(),
                    'estado'             => $estadoResumen,
                    'deleted_at'         => null,
                ],
                descripcion: $this->resolverMotivo($motivo, 'Reactivación de socio y membresía(s)')
            );

            return $socioModel->fresh();
        });
    }

    /**
     * Cambia el tipo de membresía de un socio (evitando duplicación, creaciones fantasma y sobrescritura de ANU).
     */
    public function cambiarMembresia(
        int|Socio $socio,
        string $claveActual,
        string $claveNueva,
        ?string $actor = null,
        ?string $motivo = null,
        ?string $estadoDestino = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        if ($claveActual === $claveNueva) {
            return;
        }

        DB::transaction(function () use ($socioModel, $claveActual, $claveNueva, $actor, $motivo, $estadoDestino) {
            $membresiaActual = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveActual)
                ->first();

            if (!$membresiaActual) {
                throw new LogicException(
                    "El socio #{$socioModel->id} no cuenta con la membresía '{$claveActual}' para realizar el cambio."
                );
            }

            if ($membresiaActual->estado === 'ANU') {
                throw new LogicException(
                    "No se puede cambiar la membresía '{$claveActual}' del socio #{$socioModel->id} porque se encuentra en estado 'ANU' (Anualidad vigente)."
                );
            }

            if ($membresiaActual->estado === 'CAN') {
                throw new LogicException(
                    "No se puede cambiar la membresía '{$claveActual}' del socio #{$socioModel->id} porque se encuentra cancelada ('CAN'). Reactive primero al socio."
                );
            }

            $yaTieneNueva = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveNueva)
                ->exists();

            if ($yaTieneNueva) {
                throw new LogicException(
                    "El socio #{$socioModel->id} ya tiene asignada la membresía '{$claveNueva}'. No es posible duplicar membresías."
                );
            }

            $estadoAnterior = $membresiaActual->estado;
            $estadoFinal = $estadoDestino !== null
                ? strtoupper(trim($estadoDestino))
                : ($estadoAnterior === 'INA' ? 'INA' : 'MEN');

            if (!in_array($estadoFinal, ['MEN', 'INA'], true)) {
                throw new InvalidArgumentException("El estado destino '{$estadoFinal}' no es válido para cambio de membresía.");
            }

            // 1. Actualizar socios_membresias preservando unicidad
            $membresiaActual->update([
                'clave_membresia' => $claveNueva,
                'estado'          => $estadoFinal,
            ]);

            // 2. Intercambiar cuota recurrente en socios_cuotas (auditado en cascada)
            $cuotasViejasIds = Cuota::where('clave_membresia', $claveActual)->pluck('id');
            $cuotasViejasActivas = SocioCuota::with('cuota')
                ->where('id_socio', $socioModel->id)
                ->whereIn('id_cuota', $cuotasViejasIds)
                ->get();

            if ($cuotasViejasActivas->isNotEmpty()) {
                $this->cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasViejasActivas,
                    "[Cascada automática - cambio de membresía {$claveActual} -> {$claveNueva}] Baja de cuota anterior",
                    $actor,
                    liberarLocker: false
                );
            }

            $cuotaNueva = $this->resolverCuotaRecurrenteParaMembresia($claveNueva, $estadoFinal);
            if ($cuotaNueva) {
                $this->crearCuotaMembresia(
                    $socioModel->id,
                    $cuotaNueva->id,
                    "[Cascada automática - cambio de membresía {$claveActual} -> {$claveNueva}] Asignación de cuota nueva",
                    $actor
                );
            }

            // 2.1 Sincronizar preventivamente anualidades futuras/programadas vigentes
            $this->sincronizarAnualidadesVigentesPorCambioMembresia($socioModel->id, $claveActual, $claveNueva);

            // 3. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['clave_membresia' => $claveActual, 'estado' => $estadoAnterior],
                datosNuevos: ['clave_membresia' => $claveNueva, 'estado' => $estadoFinal],
                descripcion: $this->resolverMotivo($motivo, "Cambio de membresía de {$claveActual} a {$claveNueva}")
            );

            // 4. Ajustar integrantes según las membresías activas resultantes
            $this->sincronizarIntegrantesSegunMembresiasActivas($socioModel, $actor, $motivo);
        });
    }

    /**
     * Alias de cambiarMembresia para compatibilidad con DISPATCH.md.
     */
    public function cambiarTipoMembresia(
        int|Socio $socio,
        string $claveActual,
        string $claveNueva,
        ?string $actor = null,
        ?string $motivo = null
    ): void {
        $this->cambiarMembresia($socio, $claveActual, $claveNueva, $actor, $motivo);
    }

    /**
     * Cambia el estado operativo de una membresía existente entre 'MEN' e 'INA'.
     * Bloquea mutaciones sobre membresías en 'ANU' o 'CAN' y registra auditoría CAMBIO_ESTADO_MEMBRESIA.
     */
    public function cambiarEstadoMembresia(
        int|Socio $socio,
        string $claveMembresia,
        string $nuevoEstado,
        ?string $actor = null,
        ?string $motivo = null
    ): SocioMembresia {
        $socioModel = $this->resolverSocio($socio);
        $estadoNuevo = strtoupper(trim($nuevoEstado));

        if (!in_array($estadoNuevo, ['MEN', 'INA'], true)) {
            throw new InvalidArgumentException("El nuevo estado '{$nuevoEstado}' debe ser 'MEN' o 'INA'.");
        }

        return DB::transaction(function () use ($socioModel, $claveMembresia, $estadoNuevo, $actor, $motivo) {
            $membresia = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveMembresia)
                ->first();

            if (!$membresia) {
                throw new LogicException(
                    "El socio #{$socioModel->id} no cuenta con la membresía '{$claveMembresia}'."
                );
            }

            if ($membresia->estado === 'ANU') {
                throw new LogicException(
                    "No se puede cambiar el estado de la membresía '{$claveMembresia}' del socio #{$socioModel->id} porque se encuentra en estado 'ANU' (Anualidad vigente)."
                );
            }

            if ($membresia->estado === 'CAN') {
                throw new LogicException(
                    "No se puede cambiar el estado de la membresía '{$claveMembresia}' del socio #{$socioModel->id} porque se encuentra cancelada ('CAN'). Use Reactivación."
                );
            }

            $estadoAnterior = $membresia->estado;
            if ($estadoAnterior === $estadoNuevo) {
                return $membresia;
            }

            $membresia->update(['estado' => $estadoNuevo]);

            $cuotaDeseada = $this->resolverCuotaRecurrenteParaMembresia($claveMembresia, $estadoNuevo);
            if ($cuotaDeseada) {
                $this->crearCuotaMembresia(
                    $socioModel->id,
                    $cuotaDeseada->id,
                    "[Cascada automática - cambio de estado {$claveMembresia} ({$estadoAnterior} -> {$estadoNuevo})]",
                    $actor
                );
            }

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_ESTADO_MEMBRESIA,
                entidadTipo: 'SocioMembresia',
                entidadId: $membresia->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: [
                    'clave_membresia' => $claveMembresia,
                    'estado'          => $estadoAnterior,
                ],
                datosNuevos: [
                    'clave_membresia' => $claveMembresia,
                    'estado'          => $estadoNuevo,
                ],
                descripcion: $this->resolverMotivo(
                    $motivo,
                    "Cambio de estado de membresía {$claveMembresia} de {$estadoAnterior} a {$estadoNuevo}"
                )
            );

            return $membresia->fresh();
        });
    }

    /**
     * Asigna una membresía adicional al socio (multi-membresía) evitando duplicar membresías activas.
     */
    public function asignarMembresia(
        int|Socio $socio,
        string $claveMembresia,
        string $estado = 'MEN',
        ?string $actor = null,
        ?string $motivo = null
    ): SocioMembresia {
        $socioModel = $this->resolverSocio($socio);

        return DB::transaction(function () use ($socioModel, $claveMembresia, $estado, $actor, $motivo) {
            $existenteActiva = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveMembresia)
                ->where('estado', '!=', 'CAN')
                ->exists();

            if ($existenteActiva) {
                throw new LogicException(
                    "El socio #{$socioModel->id} ya cuenta con la membresía activa '{$claveMembresia}'."
                );
            }

            $membresiasPrevias = SocioMembresia::where('id_socio', $socioModel->id)
                ->get(['clave_membresia', 'estado'])
                ->map(fn($m) => [
                    'clave_membresia' => $m->clave_membresia,
                    'estado'          => $m->estado,
                ])
                ->values()
                ->toArray();

            $membresia = SocioMembresia::updateOrCreate(
                ['id_socio' => $socioModel->id, 'clave_membresia' => $claveMembresia],
                ['estado' => $estado]
            );

            $cuota = $this->resolverCuotaRecurrenteParaMembresia($claveMembresia, $estado);
            if ($cuota) {
                $this->crearCuotaMembresia(
                    $socioModel->id,
                    $cuota->id,
                    "[Cascada automática - adquisición de membresía extra {$claveMembresia}]",
                    $actor
                );
            }

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ADQUISICION_MEMBRESIA_EXTRA,
                entidadTipo: 'SocioMembresia',
                entidadId: $membresia->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['membresias' => $membresiasPrevias],
                datosNuevos: [
                    'clave_membresia' => $claveMembresia,
                    'estado'          => $estado,
                ],
                descripcion: $this->resolverMotivo($motivo, "Adquisición de membresía extra: {$claveMembresia} (estado: {$estado})")
            );

            return $membresia;
        });
    }

    /**
     * Da de baja una membresía específica de un socio:
     * - Valida existencia y protege membresías en estado 'ANU'.
     * - Valida que el socio conserve al menos una membresía activa restante.
     * - Elimina registro en socios_membresias y su cuota asociada en socios_cuotas.
     * - Registra auditoría BAJA_MEMBRESIA y ajusta integrantes.
     */
    public function bajaMembresia(
        int|Socio $socio,
        string $claveMembresia,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        DB::transaction(function () use ($socioModel, $claveMembresia, $motivo, $actor) {
            $membresiaObjetivo = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveMembresia)
                ->first();

            if (!$membresiaObjetivo) {
                throw new LogicException(
                    "El socio #{$socioModel->id} no cuenta con la membresía '{$claveMembresia}'."
                );
            }

            if ($membresiaObjetivo->estado === 'ANU') {
                throw new LogicException(
                    "No se puede dar de baja la membresía '{$claveMembresia}' del socio #{$socioModel->id} porque se encuentra en estado 'ANU' (Anualidad vigente)."
                );
            }

            $membresiasActivasRestantes = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('estado', '!=', 'CAN')
                ->where('clave_membresia', '!=', $claveMembresia)
                ->count();

            if ($membresiasActivasRestantes < 1) {
                throw new LogicException(
                    "No se puede dar de baja la membresía '{$claveMembresia}' del socio #{$socioModel->id} porque es su única membresía activa disponible. Esta operación solo aplica para socios con más de 1 membresía."
                );
            }

            $estadoPrevio = $membresiaObjetivo->estado;

            SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveMembresia)
                ->delete();

            $cuotasIds = Cuota::where('clave_membresia', $claveMembresia)->pluck('id');
            $cuotasActivas = SocioCuota::with('cuota')
                ->where('id_socio', $socioModel->id)
                ->whereIn('id_cuota', $cuotasIds)
                ->get();

            if ($cuotasActivas->isNotEmpty()) {
                $this->cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasActivas,
                    "[Cascada automática - baja de membresía {$claveMembresia}] Eliminación de cuota recurrente",
                    $actor,
                    liberarLocker: false
                );
            }

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
                entidadTipo: 'SocioMembresia',
                entidadId: $claveMembresia,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['clave_membresia' => $claveMembresia, 'estado' => $estadoPrevio],
                datosNuevos: null,
                descripcion: $this->resolverMotivo($motivo, "Baja de membresía {$claveMembresia}")
            );

            $this->sincronizarIntegrantesSegunMembresiasActivas($socioModel, $actor, $motivo);
        });
    }

    /**
     * Alterna o establece el estado de autorización de firma a un socio.
     */
    public function cambiarEstadoFirma(
        int|Socio $socio,
        bool $habilitar,
        ?string $actor = null,
        ?string $motivo = null
    ): bool {
        $socioModel = $this->resolverSocio($socio);

        return DB::transaction(function () use ($socioModel, $habilitar, $actor, $motivo) {
            $firmaAnterior = (bool) $socioModel->firma;
            $firmaNueva = (bool) $habilitar;

            $socioModel->firma = $firmaNueva ? 1 : 0;
            $socioModel->save();

            $tipoMovimiento = $firmaNueva
                ? MovimientoAuditoria::TIPO_ACTIVACION_FIRMA
                : MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA;

            $descripcionDefecto = $firmaNueva
                ? 'Habilitación de firma autorizada por Sistemas'
                : 'Deshabilitación de firma autorizada por Sistemas';

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: $tipoMovimiento,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['firma' => $firmaAnterior ? 1 : 0],
                datosNuevos: ['firma' => $firmaNueva ? 1 : 0],
                descripcion: $this->resolverMotivo($motivo, $descripcionDefecto)
            );

            return (bool) $socioModel->firma;
        });
    }

    /**
     * Alterna la firma del socio (toggle rápido).
     */
    public function toggleFirma(
        int|Socio $socio,
        ?string $actor = null
    ): bool {
        $socioModel = $this->resolverSocio($socio);
        return $this->cambiarEstadoFirma($socioModel, !((bool) $socioModel->firma), $actor);
    }

    /**
     * Configura o remueve el límite excepcional de integrantes para un socio (NULL = regla estándar).
     * Registra auditoría EXCEPCION_INTEGRANTES_SOCIO.
     */
    public function actualizarExcepcionIntegrantes(
        int|Socio $socio,
        ?int $limite,
        ?string $motivo = null,
        ?string $actor = null
    ): Socio {
        if ($limite !== null && ($limite < 1 || $limite > 255)) {
            throw new InvalidArgumentException('El límite excepcional de integrantes debe ser un entero entre 1 y 255 (o vacío para usar la regla estándar).');
        }

        $socioModel = $this->resolverSocio($socio, allowTrashed: true);

        return DB::transaction(function () use ($socioModel, $limite, $motivo, $actor) {
            $limiteAnterior = $socioModel->limite_integrantes_excepcion !== null
                ? (int) $socioModel->limite_integrantes_excepcion
                : null;

            if ($limiteAnterior === $limite) {
                return $socioModel;
            }

            $socioModel->limite_integrantes_excepcion = $limite;
            $socioModel->save();

            $descripcionDefecto = $limite !== null
                ? "Excepción gerencial de integrantes configurada: máximo {$limite} integrante(s)"
                : 'Excepción gerencial de integrantes removida (regla estándar restaurada)';

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_EXCEPCION_INTEGRANTES_SOCIO,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['limite_integrantes_excepcion' => $limiteAnterior],
                datosNuevos: ['limite_integrantes_excepcion' => $limite],
                descripcion: $this->resolverMotivo($motivo, $descripcionDefecto)
            );

            return $socioModel->fresh();
        });
    }

    /**
     * Calcula el límite máximo de integrantes permitido para un socio dado un conjunto de claves de membresía.
     * - Retorna null si no tiene límite (al menos 1 membresía no-individual).
     * - Si todas las membresías son INDIVIDUAL, retorna max(cupoBase, limite_integrantes_excepcion ?? 0),
     *   donde cupoBase es 0 con 1 individual y 1 con doble individual (>= 2).
     */
    public function calcularLimiteEfectivoIntegrantes(Socio $socioModel, array $clavesEvaluar): ?int
    {
        $claves = array_values(array_filter(array_map(fn($c) => trim((string) $c), $clavesEvaluar)));
        if (empty($claves)) {
            return 0;
        }

        $individualesCount = 0;
        foreach ($claves as $clave) {
            if (!$this->esMembresiaIndividual($clave)) {
                return null;
            }
            $individualesCount++;
        }

        $limiteBase = $individualesCount >= 2 ? 1 : 0;
        $excepcion = ($socioModel->limite_integrantes_excepcion !== null && (int) $socioModel->limite_integrantes_excepcion > 0)
            ? (int) $socioModel->limite_integrantes_excepcion
            : 0;

        return max($limiteBase, $excepcion);
    }

    /**
     * Sincroniza el estado multi-membresía de un socio utilizando un modelo híbrido
     * de FSM en 2 niveles (Macro-Estado del Socio + Micro-Transiciones por Membresía).
     */
    public function sincronizarMembresias(
        int|Socio $socio,
        array $membresiasDeseadas,
        ?string $actor = null,
        ?string $motivo = null
    ): array {
        $socioModel = $this->resolverSocio($socio);
        $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Recepción');

        return DB::transaction(function () use ($socioModel, $membresiasDeseadas, $nombreActor, $motivo) {
            $idSocio = $socioModel->id;

            // 1. Filtrar membresías deseadas válidas
            $deseadas = collect($membresiasDeseadas)
                ->map(fn($estado) => is_array($estado) ? ($estado['estado'] ?? null) : $estado)
                ->filter(fn($estado, $clave) => !empty($clave) && !empty($estado))
                ->map(fn($estado) => strtoupper(trim((string) $estado)));

            if ($deseadas->isEmpty()) {
                throw new InvalidArgumentException("El socio debe tener al menos una membresía especificada.");
            }

            // 2. Estado actual en base de datos
            $membresiasBd = SocioMembresia::where('id_socio', $idSocio)->get();
            $mapaActual = $membresiasBd->pluck('estado', 'clave_membresia')->toArray();

            // Proteger membresías en estado ANU contra modificación/cancelación/remoción desde esta FSM
            foreach ($mapaActual as $claveAnu => $estadoBd) {
                if ($estadoBd === 'ANU' && (!$deseadas->has($claveAnu) || $deseadas->get($claveAnu) !== 'ANU')) {
                    throw new LogicException(
                        "La membresía '{$claveAnu}' se encuentra en estado 'ANU' (Anualidad vigente) y no puede modificarse ni cancelarse desde la edición de socio."
                    );
                }
            }

            $estabaEnBajaTemporal = $membresiasBd->isNotEmpty()
                && $membresiasBd->every(fn($m) => $m->estado === 'CAN');

            $activasDeseadas = $deseadas->filter(fn($e) => $e !== 'CAN');
            $seraBajaTemporal = $activasDeseadas->isEmpty() && $deseadas->isNotEmpty();

            // =====================================================================
            // NIVEL 1: MACRO-FSM DEL SOCIO (Transición global del ciclo de vida)
            // =====================================================================

            // Transición A: ACTIVO -> BAJA_TEMPORAL (todas las membresías pasan a CAN)
            if ($seraBajaTemporal) {
                if (!$estabaEnBajaTemporal) {
                    $this->bajaTemporal($socioModel, $motivo ?? 'Baja temporal por cancelación de todas las membresías', $nombreActor);
                }
                return ['macro_transicion' => 'BAJA_TEMPORAL'];
            }

            // Transición B: BAJA_TEMPORAL -> ACTIVO (Reactivación del socio)
            if ($estabaEnBajaTemporal && !$seraBajaTemporal) {
                $this->reactivar($socioModel, $activasDeseadas->toArray(), $nombreActor, $motivo);
                $membresiasBd = SocioMembresia::where('id_socio', $idSocio)->get();
                $mapaActual = $membresiasBd->pluck('estado', 'clave_membresia')->toArray();
            }

            // =====================================================================
            // NIVEL 2: MICRO-TRANSICIONES POR MEMBRESÍA (Deltas, Reemplazos y Cuotas)
            // =====================================================================
            $activasActuales = array_keys(array_filter($mapaActual, fn($e) => $e !== 'CAN'));
            $clavesCanceladasORemovidas = array_values(array_filter(
                $activasActuales,
                fn($c) => !$deseadas->has($c) || $deseadas->get($c) === 'CAN'
            ));
            $clavesAgregadasActivas = array_values(array_filter(
                $activasDeseadas->keys()->toArray(),
                fn($c) => !in_array($c, $activasActuales, true)
            ));

            // Detección de reemplazo 1-a-1 (1 activa cancelada/removida + 1 nueva activa MEN/INA)
            if (count($clavesCanceladasORemovidas) === 1 && count($clavesAgregadasActivas) === 1) {
                $claveOrigen = $clavesCanceladasORemovidas[0];
                $claveDestino = $clavesAgregadasActivas[0];
                $estadoDestino = $deseadas->get($claveDestino);

                if (
                    in_array($estadoDestino, ['MEN', 'INA'], true)
                    && !isset($mapaActual[$claveDestino])
                    && in_array($mapaActual[$claveOrigen] ?? null, ['MEN', 'INA'], true)
                ) {
                    $this->cambiarMembresia($socioModel, $claveOrigen, $claveDestino, $nombreActor, $motivo, $estadoDestino);
                    $membresiasBd = SocioMembresia::where('id_socio', $idSocio)->get();
                    $mapaActual = $membresiasBd->pluck('estado', 'clave_membresia')->toArray();
                    $clavesCanceladasORemovidas = [];
                    $clavesAgregadasActivas = [];
                }
            }

            $clavesActuales = array_keys($mapaActual);
            $clavesDeseadas = $deseadas->keys()->toArray();

            // 2.1 Membresías activas deseadas: altas nuevas y cambios de estado activos primero
            foreach ($deseadas as $clave => $estadoDeseado) {
                if ($estadoDeseado === 'CAN') {
                    continue;
                }

                if (!in_array($clave, $clavesActuales, true)) {
                    $this->asignarMembresia($socioModel, $clave, $estadoDeseado, $nombreActor, $motivo);
                } else {
                    $estadoPrevio = $mapaActual[$clave] ?? null;
                    if ($estadoPrevio !== $estadoDeseado) {
                        if (in_array($estadoPrevio, ['MEN', 'INA'], true) && in_array($estadoDeseado, ['MEN', 'INA'], true)) {
                            $this->cambiarEstadoMembresia($socioModel, $clave, $estadoDeseado, $nombreActor, $motivo);
                        } else {
                            SocioMembresia::where('id_socio', $idSocio)
                                ->where('clave_membresia', $clave)
                                ->update(['estado' => $estadoDeseado]);

                            if ($estadoDeseado === 'ANU') {
                                $cuotasMembresia = Cuota::where('clave_membresia', $clave)->pluck('id');
                                $cuotasAnuActivas = SocioCuota::with('cuota')
                                    ->where('id_socio', $idSocio)
                                    ->whereIn('id_cuota', $cuotasMembresia)
                                    ->get();

                                if ($cuotasAnuActivas->isNotEmpty()) {
                                    $this->cuotaService->darDeBajaCuotasEnCascada(
                                        $cuotasAnuActivas,
                                        "[Cascada automática - sincronización estado ANU {$clave}]",
                                        $nombreActor,
                                        liberarLocker: false
                                    );
                                }
                            } else {
                                $cuotaDeseada = $this->resolverCuotaRecurrenteParaMembresia($clave, $estadoDeseado);
                                if ($cuotaDeseada) {
                                    $this->crearCuotaMembresia(
                                        $idSocio,
                                        $cuotaDeseada->id,
                                        "[Cascada automática - sincronización de membresía {$clave}]",
                                        $nombreActor
                                    );
                                }
                            }
                        }
                    }
                }
            }

            // Sincronizar preventivamente anualidades vigentes si hubo reemplazo o cancelación + alta
            if (!empty($clavesCanceladasORemovidas) && !empty($clavesAgregadasActivas)) {
                foreach ($clavesCanceladasORemovidas as $idx => $claveRemovida) {
                    $claveReemplazo = $clavesAgregadasActivas[$idx] ?? ($clavesAgregadasActivas[0] ?? null);
                    if ($claveReemplazo) {
                        $this->sincronizarAnualidadesVigentesPorCambioMembresia($socioModel->id, $claveRemovida, $claveReemplazo);
                    }
                }
            }

            // 2.2 Cancelaciones individuales y membresías removidas
            foreach ($deseadas as $clave => $estadoDeseado) {
                if ($estadoDeseado === 'CAN' && in_array($clave, $clavesActuales, true)) {
                    $this->bajaMembresia($socioModel, $clave, $motivo ?? 'Cancelación de membresía individual', $nombreActor);
                }
            }

            foreach ($clavesActuales as $claveActual) {
                if (!in_array($claveActual, $clavesDeseadas, true)) {
                    $this->bajaMembresia($socioModel, $claveActual, $motivo ?? 'Membresía removida de la cuenta', $nombreActor);
                }
            }

            // 2.3 Garantía de Idempotencia de Cuotas para Membresías Activas (MEN, INA)
            foreach ($activasDeseadas as $clave => $estadoDeseado) {
                if ($estadoDeseado === 'ANU') {
                    continue;
                }

                $cuotaActivaExiste = SocioCuota::where('id_socio', $idSocio)
                    ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $clave))
                    ->exists();

                if (!$cuotaActivaExiste) {
                    $cuotaRecuperada = $this->resolverCuotaRecurrenteParaMembresia($clave, $estadoDeseado);
                    if ($cuotaRecuperada) {
                        $this->crearCuotaMembresia(
                            $idSocio,
                            $cuotaRecuperada->id,
                            "[Cascada automática - sincronización idempotente de membresía {$clave}]",
                            $nombreActor
                        );
                    }
                }
            }

            // Ajustar integrantes activos conforme al estado final de membresías del socio
            $this->sincronizarIntegrantesSegunMembresiasActivas($socioModel, $nombreActor, $motivo);

            return [
                'macro_transicion'   => $estabaEnBajaTemporal && !$seraBajaTemporal ? 'REACTIVACION' : 'ACTIVO',
                'membresias_activas' => $activasDeseadas->keys()->toArray(),
            ];
        }, 3);
    }

    // =========================================================================
    // Métodos Auxiliares
    // =========================================================================

    /**
     * Resuelve de manera segura la cuota recurrente (MEN / INA / FIJA) asociada a una membresía.
     * Excluye explícitamente cualquier cuota anual ('%ANU%') para prevenir cargos indebidos.
     */
    public function resolverCuotaRecurrenteParaMembresia(string $claveMembresia, string $estado = 'MEN'): ?Cuota
    {
        $estadoNorm = strtoupper(trim($estado));
        $claveLimpia = trim($claveMembresia);

        if ($claveLimpia === '' || in_array($estadoNorm, ['ANU', 'CAN'], true)) {
            return null;
        }

        $excluirAnuales = fn($q) => $q->whereRaw("UPPER(COALESCE(tipo, '')) NOT LIKE '%ANU%'");

        $cuota = Cuota::where('clave_membresia', $claveMembresia)
            ->where('tipo', $estadoNorm)
            ->tap($excluirAnuales)
            ->first();

        if (!$cuota && $estadoNorm !== 'MEN') {
            $cuota = Cuota::where('clave_membresia', $claveMembresia)
                ->where('tipo', 'MEN')
                ->tap($excluirAnuales)
                ->first();
        }

        if (!$cuota) {
            $cuota = Cuota::where('clave_membresia', $claveMembresia)
                ->where('tipo', 'FIJA')
                ->tap($excluirAnuales)
                ->first();
        }

        if (!$cuota) {
            $tiposPermitidos = array_values(array_unique([$estadoNorm, 'MEN', 'FIJA']));
            $cuota = Cuota::whereRaw('TRIM(clave_membresia) = ?', [$claveLimpia])
                ->whereIn('tipo', $tiposPermitidos)
                ->tap($excluirAnuales)
                ->first();
        }

        if (!$cuota) {
            Log::channel('sistemas')->info(
                "SocioService: No existe cuota recurrente (MEN/INA/FIJA) para la membresía '{$claveMembresia}' en estado '{$estadoNorm}'.",
                [
                    'clave_membresia' => $claveMembresia,
                    'estado'          => $estadoNorm,
                ]
            );
        }

        return $cuota;
    }

    /**
     * Evalúa si el socio tiene cupo disponible para registrar o reactivar integrantes
     * según sus membresías activas actuales.
     *
     * @return array{permitido: bool, limite: ?int, actuales: int, motivo: ?string}
     */
    public function evaluarCapacidadIntegrantes(int|Socio $socio): array
    {
        $socioModel = $this->resolverSocio($socio, allowTrashed: true);
        $actuales = IntegrantesSocio::where('id_socio', $socioModel->id)->count();

        if ($socioModel->trashed()) {
            return [
                'permitido' => false,
                'limite'    => 0,
                'actuales'  => $actuales,
                'motivo'    => "El socio #{$socioModel->id} se encuentra dado de baja definitiva.",
            ];
        }

        $clavesActivas = SocioMembresia::where('id_socio', $socioModel->id)
            ->where('estado', '!=', 'CAN')
            ->pluck('clave_membresia')
            ->values()
            ->toArray();

        if (empty($clavesActivas)) {
            return [
                'permitido' => false,
                'limite'    => 0,
                'actuales'  => $actuales,
                'motivo'    => "El socio #{$socioModel->id} no cuenta con membresías activas (baja temporal o sin membresía); no se permite registrar ni reactivar integrantes.",
            ];
        }

        $limiteEfectivo = $this->calcularLimiteEfectivoIntegrantes($socioModel, $clavesActivas);

        if ($limiteEfectivo === null) {
            return [
                'permitido' => true,
                'limite'    => null,
                'actuales'  => $actuales,
                'motivo'    => null,
            ];
        }

        if ($limiteEfectivo === 0) {
            $clavesStr = implode(', ', $clavesActivas);
            return [
                'permitido' => false,
                'limite'    => 0,
                'actuales'  => $actuales,
                'motivo'    => "El socio #{$socioModel->id} tiene únicamente membresía INDIVIDUAL ({$clavesStr}), por lo que no se permiten integrantes.",
            ];
        }

        $tieneExcepcion = $socioModel->limite_integrantes_excepcion !== null
            && (int) $socioModel->limite_integrantes_excepcion > 0;

        if ($actuales >= $limiteEfectivo) {
            $motivoTope = $tieneExcepcion
                ? "El socio #{$socioModel->id} ya alcanzó el límite excepcional autorizado de {$limiteEfectivo} integrante(s) activo(s)."
                : "El socio #{$socioModel->id} cuenta con Doble Membresía Individual y ya alcanzó el límite máximo de 1 integrante activo.";

            return [
                'permitido' => false,
                'limite'    => $limiteEfectivo,
                'actuales'  => $actuales,
                'motivo'    => $motivoTope,
            ];
        }

        return [
            'permitido' => true,
            'limite'    => $limiteEfectivo,
            'actuales'  => $actuales,
            'motivo'    => null,
        ];
    }

    /**
     * Sincroniza preventivamente anualidades vigentes (fecha_fin >= hoy) cuando un socio
     * cambia de membresía mientras tiene una anualidad activa o programada (Caso 5).
     */
    protected function sincronizarAnualidadesVigentesPorCambioMembresia(
        int $idSocio,
        string $claveAnterior,
        string $claveNueva
    ): void {
        if ($claveAnterior === $claveNueva) {
            return;
        }

        $hoy = now()->toDateString();

        $anualidadesVigentes = Anualidad::where('id_socio', $idSocio)
            ->where('clave_mem_f', $claveAnterior)
            ->where('fecha_fin', '>=', $hoy)
            ->get();

        foreach ($anualidadesVigentes as $anualidad) {
            $anualidad->clave_mem_f = $claveNueva;
            $anualidad->save();

            Log::channel('sistemas')->info(
                'Sincronización preventiva de anualidad vigente tras cambio de membresía en SocioService.',
                [
                    'id_socio'       => $idSocio,
                    'id_anualidad'   => $anualidad->id,
                    'clave_anterior' => $claveAnterior,
                    'clave_nueva'    => $claveNueva,
                    'fecha_fin'      => $anualidad->fecha_fin,
                ]
            );
        }
    }

    /**
     * Obtiene la clave de membresía de mayor costo mensual del socio.
     */
    public function obtenerMembresiaMayorCosto(int $idSocio, $membresias = null): ?string
    {
        $coleccion = $membresias ?? SocioMembresia::where('id_socio', $idSocio)->get();

        if ($coleccion->isEmpty()) {
            return null;
        }

        $candidatos = $coleccion->map(function ($m) {
            $clave = is_array($m) ? ($m['clave_membresia'] ?? null) : $m->clave_membresia;
            $cuotaMEN = Cuota::where('clave_membresia', $clave)
                ->where('tipo', 'MEN')
                ->first();

            return [
                'clave' => $clave,
                'monto' => $cuotaMEN ? (float) $cuotaMEN->monto : 0.0,
            ];
        })->sortByDesc('monto');

        return $candidatos->first()['clave'] ?? null;
    }

    protected function resolverSocio(int|Socio $socio, bool $allowTrashed = false): Socio
    {
        $socioModel = $socio instanceof Socio
            ? $socio
            : ($allowTrashed ? Socio::withTrashed()->findOrFail($socio) : Socio::findOrFail($socio));

        if (!$allowTrashed && $socioModel->trashed()) {
            throw new LogicException("No se pueden realizar operaciones sobre el socio #{$socioModel->id} porque ya se encuentra dado de baja definitiva.");
        }

        return $socioModel;
    }

    protected function obtenerNombreCompleto(Socio $socio): string
    {
        return trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}");
    }

    protected function resolverMotivo(?string $motivo, string $porDefecto): string
    {
        return ($motivo !== null && trim($motivo) !== '') ? trim($motivo) : $porDefecto;
    }

    protected function liberarLockersDeSocio(int $idSocio, string $usuario, string $motivo): void
    {
        $lockersCuotas = SocioCuota::where('id_socio', $idSocio)
            ->whereNotNull('id_locker')
            ->pluck('id_locker')
            ->toArray();

        $lockersOcupados = Locker::where('id_socio_actual', $idSocio)
            ->where('estado_actual', LockersConstants::ENUM_ESTADO_LOCKER[1])
            ->pluck('id_locker')
            ->toArray();

        $lockersUnicos = array_unique(array_filter(array_merge($lockersCuotas, $lockersOcupados)));

        foreach ($lockersUnicos as $idLocker) {
            $locker = Locker::find($idLocker);
            if ($locker && $locker->estado_actual === LockersConstants::ENUM_ESTADO_LOCKER[1]) {
                $this->lockerService->bajaLocker((int) $idLocker, $usuario, $motivo);
            }
        }
    }

    /**
     * Crea o actualiza una cuota activa para el socio garantizando unicidad por (id_socio, clave_membresia)
     * cuando la cuota pertenece a una membresía, auditando altas, cambios y depuración de duplicados.
     */
    public function crearCuotaMembresia(
        int $idSocio,
        int $idCuota,
        ?string $motivoCascada = null,
        ?string $actor = null
    ): SocioCuota {
        $cuota = Cuota::find($idCuota);
        $motivoBase = $motivoCascada ?? '[Cascada automática - sincronización de membresía]';

        if ($cuota && !empty($cuota->clave_membresia)) {
            $existentesMismaMembresia = SocioCuota::with('cuota')
                ->where('id_socio', $idSocio)
                ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $cuota->clave_membresia))
                ->orderBy('id')
                ->get();

            if ($existentesMismaMembresia->isNotEmpty()) {
                $principal = $existentesMismaMembresia->firstWhere('id_cuota', $idCuota)
                    ?? $existentesMismaMembresia->first();

                if ((int) $principal->id_cuota !== (int) $idCuota) {
                    $idCuotaAnterior = (int) $principal->id_cuota;
                    $descAnterior = $principal->cuota?->descripcion;
                    $principal->update(['id_cuota' => $idCuota]);

                    $this->cuotaService->registrarAuditoriaCambioCuotaCascada(
                        $principal,
                        $idCuotaAnterior,
                        $descAnterior,
                        (int) $idCuota,
                        $cuota->descripcion,
                        $motivoBase,
                        $actor
                    );
                }

                $sobrantes = $existentesMismaMembresia
                    ->where('id', '!=', $principal->id)
                    ->values();

                if ($sobrantes->isNotEmpty()) {
                    $this->cuotaService->darDeBajaCuotasEnCascada(
                        $sobrantes,
                        "{$motivoBase} Depuración de cuota duplicada",
                        $actor,
                        liberarLocker: false
                    );
                }

                return $principal->fresh();
            }
        } else {
            $activa = SocioCuota::where('id_socio', $idSocio)
                ->where('id_cuota', $idCuota)
                ->first();

            if ($activa) {
                return $activa;
            }
        }

        $creada = SocioCuota::create([
            'id_socio' => $idSocio,
            'id_cuota' => $idCuota,
        ]);

        $this->cuotaService->registrarAuditoriaAsignacionCascada(
            $creada,
            $motivoBase,
            $actor
        );

        return $creada;
    }

    /**
     * Alias de compatibilidad hacia crearCuotaMembresia.
     */
    public function restaurarOCrearSocioCuota(int $idSocio, int $idCuota): SocioCuota
    {
        return $this->crearCuotaMembresia($idSocio, $idCuota);
    }

    /**
     * Determina si una clave de membresía corresponde a tipo INDIVIDUAL.
     */
    public function esMembresiaIndividual(string $clave): bool
    {
        $claveLimpia = strtoupper(trim($clave));
        $membresia = Membresias::find($clave) ?? Membresias::find($claveLimpia);

        if ($membresia) {
            return stripos((string) $membresia->descripcion, 'INDIVIDUAL') !== false;
        }

        return $claveLimpia === 'IND'
            || str_ends_with($claveLimpia, '-I')
            || str_contains($claveLimpia, 'IND');
    }

    /**
     * Evalúa las membresías activas (estado != 'CAN') del socio y ajusta sus integrantes activos:
     * - Si tiene al menos 1 membresía activa NO individual: conserva todos los integrantes.
     * - Si todas son INDIVIDUAL y tiene < 2 (1 sola Individual): da de baja todos los integrantes activos.
     * - Si todas son INDIVIDUAL y tiene >= 2 (Doble Individual): conserva solo el 1° registrado (orderBy id) y da de baja el resto.
     */
    public function sincronizarIntegrantesSegunMembresiasActivas(
        Socio $socioModel,
        ?string $actor = null,
        ?string $motivo = null,
        bool $incluirCanceladas = false
    ): void {
        $integrantesActivos = IntegrantesSocio::where('id_socio', $socioModel->id)
            ->orderBy('id')
            ->get();

        if ($integrantesActivos->isEmpty()) {
            return;
        }

        $query = SocioMembresia::where('id_socio', $socioModel->id);
        if (!$incluirCanceladas) {
            $query->where('estado', '!=', 'CAN');
        }
        $clavesActivas = $query->pluck('clave_membresia')->toArray();

        if (empty($clavesActivas)) {
            return;
        }

        $limiteEfectivo = $this->calcularLimiteEfectivoIntegrantes($socioModel, $clavesActivas);

        if ($limiteEfectivo === null || $integrantesActivos->count() <= $limiteEfectivo) {
            return;
        }

        $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');
        $motivoLimpio = ($motivo !== null && trim($motivo) !== '') ? trim($motivo) : null;

        if ($limiteEfectivo === 0) {
            $motivoBaja = $motivoLimpio
                ? "[Cascada automática - membresía individual única] Motivo origen: {$motivoLimpio}"
                : '[Cascada automática - membresía individual única] Baja de integrante por configuración de membresías';

            foreach ($integrantesActivos as $integrante) {
                $this->integranteService->darDeBaja($integrante, $motivoBaja, $nombreActor);
            }
        } else {
            $tieneExcepcion = $socioModel->limite_integrantes_excepcion !== null
                && (int) $socioModel->limite_integrantes_excepcion > 0
                && ($limiteEfectivo > 1 || count($clavesActivas) < 2);

            $etiquetaLimite = $tieneExcepcion
                ? "límite excepcional de {$limiteEfectivo} integrante(s)"
                : 'límite de doble membresía individual';

            $motivoReduccion = $motivoLimpio
                ? "[Cascada automática - {$etiquetaLimite}] Motivo origen: {$motivoLimpio}"
                : "[Cascada automática - {$etiquetaLimite}] Baja de integrante excedente";

            foreach ($integrantesActivos->skip($limiteEfectivo) as $integrante) {
                $this->integranteService->darDeBaja($integrante, $motivoReduccion, $nombreActor);
            }
        }
    }
}
