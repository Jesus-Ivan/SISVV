<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\Cuota;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class SocioService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null,
        protected ?LockerService $lockerService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
        $this->lockerService = $lockerService ?? app(LockerService::class);
    }

    /**
     * Da de baja temporal al socio:
     * - Establece membresías activas en 'CAN'.
     * - Libera casilleros asignados vía LockerService::bajaLocker.
     * - Remueve cuotas de membresía en socios_cuotas.
     * - Registra auditoría BAJA_TEMPORAL_MEMBRESIA.
     */
    public function bajaTemporal(
        int|Socio $socio,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        DB::transaction(function () use ($socioModel, $motivo, $actor) {
            $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');

            // 1. Snapshot de membresías previas
            $membresiasPrevias = SocioMembresia::where('id_socio', $socioModel->id)->get();
            $datosAnteriores = [
                'membresias' => $membresiasPrevias->map(fn($m) => [
                    'clave_membresia' => $m->clave_membresia,
                    'estado'          => $m->estado,
                ])->toArray(),
            ];

            // 2. Dejar únicamente la membresía de mayor costo en estado 'CAN', eliminar el resto
            $claveMayorCosto = $this->obtenerMembresiaMayorCosto($socioModel->id, $membresiasPrevias);

            if ($claveMayorCosto) {
                // Eliminar todas las membresías del socio excepto la de mayor costo
                SocioMembresia::where('id_socio', $socioModel->id)
                    ->where('clave_membresia', '!=', $claveMayorCosto)
                    ->delete();

                // Asegurar que la de mayor costo quede con estado CAN
                SocioMembresia::updateOrCreate(
                    ['id_socio' => $socioModel->id, 'clave_membresia' => $claveMayorCosto],
                    ['estado' => 'CAN']
                );
            } else {
                SocioMembresia::where('id_socio', $socioModel->id)->update(['estado' => 'CAN']);
            }

            // 3. Liberar casilleros del socio
            $this->liberarLockersDeSocio($socioModel->id, $nombreActor, $motivo ?? 'Baja temporal del socio');

            // 4. Eliminar cuotas de membresía de socios_cuotas
            SocioCuota::where('id_socio', $socioModel->id)
                ->whereIn('id_cuota', Cuota::whereNotNull('clave_membresia')->pluck('id'))
                ->delete();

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
        });
    }

    /**
     * Da de baja definitiva al socio:
     * - Libera casilleros asignados vía LockerService::bajaLocker.
     * - Ejecuta soft delete del modelo Socio.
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

            // 1. Liberar casilleros del socio
            $this->liberarLockersDeSocio($socioModel->id, $nombreActor, $motivo ?? 'Baja definitiva del socio');

            // 2. Ejecutar soft delete del socio
            $socioModel->delete();

            // 3. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['deleted_at' => null],
                datosNuevos: ['deleted_at' => now()->toDateTimeString()],
                descripcion: $motivo ?? 'Baja definitiva del socio'
            );
        });
    }

    /**
     * Reactiva a un socio en baja temporal o eliminado suavemente:
     * - Restaura socio si estaba soft-deleted.
     * - Establece membresías en estado activo ('MEN') o crea nuevas.
     * - Crea cuota mensual en socios_cuotas para la membresía principal.
     * - Registra auditoría REACTIVACION_SOCIO.
     */
    public function reactivar(
        int|Socio $socio,
        array $clavesMembresias = [],
        ?string $actor = null
    ): Socio {
        $socioModel = $this->resolverSocio($socio, allowTrashed: true);

        return DB::transaction(function () use ($socioModel, $clavesMembresias, $actor) {
            $estabaEliminado = $socioModel->trashed();

            // 1. Restaurar socio si estaba eliminado suavemente
            if ($estabaEliminado) {
                $socioModel->restore();
            }

            // 2. Reactivar o asignar membresías
            if (!empty($clavesMembresias)) {
                foreach ($clavesMembresias as $clave) {
                    SocioMembresia::updateOrCreate(
                        ['id_socio' => $socioModel->id, 'clave_membresia' => $clave],
                        ['estado' => 'MEN']
                    );

                    // Crear nueva cuota mensual en socios_cuotas a partir de la clave de membresía deseada
                    $cuotaMEN = Cuota::where('clave_membresia', $clave)->where('tipo', 'MEN')->first()
                        ?? Cuota::where('clave_membresia', $clave)->where('tipo', 'FIJA')->first()
                        ?? Cuota::where('clave_membresia', $clave)->first()
                        ?? Cuota::whereRaw('TRIM(clave_membresia) = ?', [trim($clave)])->first();

                    if ($cuotaMEN) {
                        $this->crearCuotaMembresia($socioModel->id, $cuotaMEN->id);
                    }
                }
            } else {
                // Reactivar membresías existentes que estén en CAN
                $membresiasCan = SocioMembresia::where('id_socio', $socioModel->id)
                    ->where('estado', 'CAN')
                    ->get();

                foreach ($membresiasCan as $mb) {
                    $mb->update(['estado' => 'MEN']);

                    $cuotaMEN = Cuota::where('clave_membresia', $mb->clave_membresia)->where('tipo', 'MEN')->first()
                        ?? Cuota::where('clave_membresia', $mb->clave_membresia)->where('tipo', 'FIJA')->first()
                        ?? Cuota::where('clave_membresia', $mb->clave_membresia)->first()
                        ?? Cuota::whereRaw('TRIM(clave_membresia) = ?', [trim($mb->clave_membresia)])->first();

                    if ($cuotaMEN) {
                        $this->crearCuotaMembresia($socioModel->id, $cuotaMEN->id);
                    }
                }

                if ($membresiasCan->isEmpty()) {
                    $todas = SocioMembresia::where('id_socio', $socioModel->id)->get();
                    foreach ($todas as $mb) {
                        $mb->update(['estado' => 'MEN']);
                        $cuotaMEN = Cuota::where('clave_membresia', $mb->clave_membresia)->where('tipo', 'MEN')->first()
                            ?? Cuota::where('clave_membresia', $mb->clave_membresia)->first();
                        if ($cuotaMEN) {
                            $this->crearCuotaMembresia($socioModel->id, $cuotaMEN->id);
                        }
                    }
                }
            }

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
                    'membresias'     => $socioModel->socioMembresias,
                    'deleted_at' => $estabaEliminado ? $socioModel->deleted_at?->toDateTimeString() : null,
                ],
                datosNuevos: [
                    'membresias'     => $clavesMembresias,
                    'deleted_at' => null,
                ],
                descripcion: 'Reactivación de socio y membresía(s)'
            );

            return $socioModel->fresh();
        });
    }

    /**
     * Cambia el tipo de membresía de un socio:
     * - Actualiza de claveActual a claveNueva.
     * - Intercambia cuota mensual en socios_cuotas.
     * - Registra auditoría CAMBIO_TIPO_MEMBRESIA.
     */
    public function cambiarMembresia(
        int|Socio $socio,
        string $claveActual,
        string $claveNueva,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        // Guard: Si la membresía actual y nueva son idénticas, no realizar mutación ni borrar registros
        if ($claveActual === $claveNueva) {
            return;
        }

        DB::transaction(function () use ($socioModel, $claveActual, $claveNueva, $actor) {
            // 1. Actualizar socios_membresias
            $membresiaActual = SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveActual)
                ->first();

            if ($membresiaActual) {
                $membresiaActual->update([
                    'clave_membresia' => $claveNueva,
                    'estado'          => 'MEN',
                ]);
            } else {
                SocioMembresia::create([
                    'id_socio'        => $socioModel->id,
                    'clave_membresia' => $claveNueva,
                    'estado'          => 'MEN',
                ]);
            }

            // Asegurar que no quede rastro de claveActual
            SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveActual)
                ->delete();

            // 2. Intercambiar cuota en socios_cuotas
            $cuotasViejas = Cuota::where('clave_membresia', $claveActual)->pluck('id');
            SocioCuota::where('id_socio', $socioModel->id)
                ->whereIn('id_cuota', $cuotasViejas)
                ->delete();

            $cuotaNueva = Cuota::where('clave_membresia', $claveNueva)->where('tipo', 'MEN')->first()
                ?? Cuota::where('clave_membresia', $claveNueva)->first();

            if ($cuotaNueva) {
                $this->crearCuotaMembresia($socioModel->id, $cuotaNueva->id);
            }

            // 3. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
                entidadTipo: 'Socio',
                entidadId: $socioModel->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['clave_membresia' => $claveActual],
                datosNuevos: ['clave_membresia' => $claveNueva, 'estado' => 'MEN'],
                descripcion: "Cambio de membresía de {$claveActual} a {$claveNueva}"
            );
        });
    }

    /**
     * Alias de cambiarMembresia para compatibilidad con DISPATCH.md.
     */
    public function cambiarTipoMembresia(
        int|Socio $socio,
        string $claveActual,
        string $claveNueva,
        ?string $actor = null
    ): void {
        $this->cambiarMembresia($socio, $claveActual, $claveNueva, $actor);
    }

    /**
     * Asigna una membresía adicional al socio (multi-membresía):
     * - Crea/activa registro en socios_membresias.
     * - Agrega cuota mensual correspondiente en socios_cuotas.
     * - Registra auditoría ADQUISICION_MEMBRESIA_EXTRA.
     */
    public function asignarMembresia(
        int|Socio $socio,
        string $claveMembresia,
        string $estado = 'MEN',
        ?string $actor = null
    ): SocioMembresia {
        $socioModel = $this->resolverSocio($socio);

        return DB::transaction(function () use ($socioModel, $claveMembresia, $estado, $actor) {
            $membresia = SocioMembresia::updateOrCreate(
                ['id_socio' => $socioModel->id, 'clave_membresia' => $claveMembresia],
                ['estado' => $estado]
            );

            // Si es activa (no cancelada ni anualidad diferida), crear cuota recurrente
            if ($estado !== 'CAN' && $estado !== 'ANU') {
                $cuota = Cuota::where('clave_membresia', $claveMembresia)->where('tipo', $estado)->first()
                    ?? Cuota::where('clave_membresia', $claveMembresia)->where('tipo', 'MEN')->first()
                    ?? Cuota::where('clave_membresia', $claveMembresia)->first();

                if ($cuota) {
                    $this->crearCuotaMembresia($socioModel->id, $cuota->id);
                }
            }

            // Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ADQUISICION_MEMBRESIA_EXTRA,
                entidadTipo: 'SocioMembresia',
                entidadId: $membresia->id,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: null,
                datosNuevos: [
                    'clave_membresia' => $claveMembresia,
                    'estado'          => $estado,
                ],
                descripcion: "Adquisición de membresía extra: {$claveMembresia} (estado: {$estado})"
            );

            return $membresia;
        });
    }

    /**
     * Da de baja una membresía específica de un socio:
     * - Elimina registro en socios_membresias.
     * - Remueve cuota asociada en socios_cuotas.
     * - Registra auditoría BAJA_MEMBRESIA.
     */
    public function bajaMembresia(
        int|Socio $socio,
        string $claveMembresia,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $socioModel = $this->resolverSocio($socio);

        DB::transaction(function () use ($socioModel, $claveMembresia, $motivo, $actor) {
            SocioMembresia::where('id_socio', $socioModel->id)
                ->where('clave_membresia', $claveMembresia)
                ->delete();

            $cuotas = Cuota::where('clave_membresia', $claveMembresia)->pluck('id');
            SocioCuota::where('id_socio', $socioModel->id)
                ->whereIn('id_cuota', $cuotas)
                ->delete();

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
                entidadTipo: 'SocioMembresia',
                entidadId: $claveMembresia,
                idSocio: $socioModel->id,
                socioNombre: $this->obtenerNombreCompleto($socioModel),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['clave_membresia' => $claveMembresia],
                datosNuevos: null,
                descripcion: $motivo ?? "Baja de membresía {$claveMembresia}"
            );
        });
    }

    /**
     * Alterna o establece el estado de autorización de firma a un socio.
     * Registra auditoría ACTIVACION_FIRMA o DESACTIVACION_FIRMA.
     */
    public function cambiarEstadoFirma(
        int|Socio $socio,
        bool $habilitar,
        ?string $actor = null
    ): bool {
        $socioModel = $this->resolverSocio($socio);

        return DB::transaction(function () use ($socioModel, $habilitar, $actor) {
            $firmaAnterior = (bool) $socioModel->firma;
            $firmaNueva = (bool) $habilitar;

            $socioModel->firma = $firmaNueva ? 1 : 0;
            $socioModel->save();

            $tipoMovimiento = $firmaNueva
                ? MovimientoAuditoria::TIPO_ACTIVACION_FIRMA
                : MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA;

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
                descripcion: $firmaNueva
                    ? 'Habilitación de firma autorizada por Sistemas'
                    : 'Deshabilitación de firma autorizada por Sistemas'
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
     * Sincroniza el estado multi-membresía de un socio utilizando un modelo híbrido
     * de FSM en 2 niveles (Macro-Estado del Socio + Micro-Transiciones por Membresía).
     *
     * @param int|Socio $socio Instancia o ID del socio.
     * @param array<string, string|null> $membresiasDeseadas Mapa clave_membresia => estado (MEN, INA, ANU, CAN).
     * @param string|null $actor Nombre del usuario o proceso que realiza el cambio.
     * @param string|null $motivo Motivo opcional para auditoría de bajas.
     * @return array Resumen de acciones ejecutadas.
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

            // 1. Filtrar membresías deseadas válidas (ignorar valores nulos o vacíos)
            $deseadas = collect($membresiasDeseadas)
                ->filter(fn($estado, $clave) => !empty($clave) && !empty($estado))
                ->map(fn($estado) => strtoupper(trim($estado)));

            if ($deseadas->isEmpty()) {
                throw new \InvalidArgumentException("El socio debe tener al menos una membresía especificada.");
            }

            // 2. Estado actual en base de datos
            $membresiasBd = SocioMembresia::where('id_socio', $idSocio)->get();
            $mapaActual = $membresiasBd->pluck('estado', 'clave_membresia')->toArray();

            // Macro-Estado: ¿Estaba en baja temporal? (todas en CAN)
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
                $this->reactivar($socioModel, $activasDeseadas->keys()->toArray(), $nombreActor);
                // Recargar mapa tras reactivación
                $membresiasBd = SocioMembresia::where('id_socio', $idSocio)->get();
                $mapaActual = $membresiasBd->pluck('estado', 'clave_membresia')->toArray();
            }

            // =====================================================================
            // NIVEL 2: MICRO-TRANSICIONES POR MEMBRESÍA (Deltas y Cuota Inmediata)
            // =====================================================================
            $clavesActuales = array_keys($mapaActual);
            $clavesDeseadas = $deseadas->keys()->toArray();

            // 2.1 Membresías deseadas: Altas nuevas, Bajas individuales y Cambios de estado
            foreach ($deseadas as $clave => $estadoDeseado) {
                if (!in_array($clave, $clavesActuales, true)) {
                    // Membresía extra nueva (solo si es activa)
                    if ($estadoDeseado !== 'CAN') {
                        $this->asignarMembresia($socioModel, $clave, $estadoDeseado, $nombreActor);
                    }
                } else {
                    // Membresía existente:
                    if ($estadoDeseado === 'CAN') {
                        // Cancelación individual: cuando el socio continúa activo con otra membresía,
                        // se elimina de socios_membresias y se borra su cuota vía bajaMembresia()
                        $this->bajaMembresia($socioModel, $clave, $motivo ?? 'Cancelación de membresía individual', $nombreActor);
                    } else {
                        $estadoPrevio = $mapaActual[$clave] ?? null;
                        if ($estadoPrevio !== $estadoDeseado) {
                            SocioMembresia::where('id_socio', $idSocio)
                                ->where('clave_membresia', $clave)
                                ->update(['estado' => $estadoDeseado]);

                            // Ajuste directo de cuota para esta membresía modificada
                            $cuotasMembresia = Cuota::where('clave_membresia', $clave)->pluck('id');
                            if ($estadoDeseado === 'ANU') {
                                // En ANU no lleva cargo fijo mensual recurrente
                                SocioCuota::where('id_socio', $idSocio)->whereIn('id_cuota', $cuotasMembresia)->delete();
                            } else {
                                // En MEN o INA: asegurar la cuota del nuevo estado
                                $cuotaDeseada = Cuota::where('clave_membresia', $clave)->where('tipo', $estadoDeseado)->first()
                                    ?? Cuota::where('clave_membresia', $clave)->where('tipo', 'MEN')->first();
                                if ($cuotaDeseada) {
                                    $sc = SocioCuota::where('id_socio', $idSocio)->whereIn('id_cuota', $cuotasMembresia)->first();
                                    if ($sc) {
                                        $sc->update(['id_cuota' => $cuotaDeseada->id, 'auto_delete' => true]);
                                    } else {
                                        $this->crearCuotaMembresia($idSocio, $cuotaDeseada->id);
                                    }
                                }
                            }
                        }
                    }
                }
            }

            // 2.2 Membresías removidas (existían en BD pero ya no están en las deseadas)
            foreach ($clavesActuales as $claveActual) {
                if (!in_array($claveActual, $clavesDeseadas, true)) {
                    // bajaMembresia ya elimina la membresía, borra su cuota y registra auditoría
                    $this->bajaMembresia($socioModel, $claveActual, $motivo ?? 'Membresía removida de la cuenta', $nombreActor);
                }
            }

            // 2.3 Garantía de Idempotencia de Cuotas para Membresías Activas (MEN, INA)
            // Asegura que toda membresía activa tenga una cuota mensual creada en socios_cuotas a partir del catálogo
            foreach ($activasDeseadas as $clave => $estadoDeseado) {
                if ($estadoDeseado === 'ANU') {
                    continue;
                }

                $cuotaActivaExiste = SocioCuota::where('id_socio', $idSocio)
                    ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $clave))
                    ->exists();

                if (!$cuotaActivaExiste) {
                    $cuotaRecuperada = Cuota::where('clave_membresia', $clave)->where('tipo', $estadoDeseado)->first()
                        ?? Cuota::where('clave_membresia', $clave)->where('tipo', 'MEN')->first()
                        ?? Cuota::where('clave_membresia', $clave)->where('tipo', 'FIJA')->first()
                        ?? Cuota::where('clave_membresia', $clave)->first()
                        ?? Cuota::whereRaw('TRIM(clave_membresia) = ?', [trim($clave)])->first();

                    if ($cuotaRecuperada) {
                        $this->crearCuotaMembresia($idSocio, $cuotaRecuperada->id);
                    }
                }
            }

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

    protected function liberarLockersDeSocio(int $idSocio, string $usuario, string $motivo): void
    {
        // 1. Lockers en socios_cuotas con id_locker
        $lockersCuotas = SocioCuota::where('id_socio', $idSocio)
            ->whereNotNull('id_locker')
            ->pluck('id_locker')
            ->toArray();

        // 2. Lockers ocupados en tabla locker por el socio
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
     * Crea una nueva cuota activa para el socio a partir del catálogo de cuotas.
     * Si ya existe un registro activo (no eliminado), asegura auto_delete y lo conserva para evitar duplicados.
     * Si no existe activo, crea un nuevo registro sin restaurar cuotas pasadas eliminadas.
     */
    public function crearCuotaMembresia(int $idSocio, int $idCuota): SocioCuota
    {
        // 1. Si ya existe un registro activo (no eliminado), asegurar auto_delete y retornar
        $activa = SocioCuota::where('id_socio', $idSocio)
            ->where('id_cuota', $idCuota)
            ->first();

        if ($activa) {
            $activa->update(['auto_delete' => true]);
            return $activa;
        }

        // 2. Si no existe cuota activa, crear un nuevo registro limpio
        return SocioCuota::create([
            'id_socio'    => $idSocio,
            'id_cuota'    => $idCuota,
            'auto_delete' => true,
        ]);
    }

    /**
     * Alias de compatibilidad hacia crearCuotaMembresia.
     */
    public function restaurarOCrearSocioCuota(int $idSocio, int $idCuota): SocioCuota
    {
        return $this->crearCuotaMembresia($idSocio, $idCuota);
    }
}
