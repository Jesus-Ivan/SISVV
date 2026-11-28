<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\Cuota;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class CuotaService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null,
        protected ?LockerService $lockerService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
        $this->lockerService = $lockerService ?? app(LockerService::class);
    }

    /**
     * Asigna una cuota fija a un socio, con opción de precio personalizado o casillero.
     * Registra auditoría ASIGNACION_CUOTA_FIJA y, si el casillero está disponible, delega a LockerService.
     */
    public function asignarCuotaFija(
        int|Socio $socio,
        int|Cuota $cuota,
        ?float $montoPersonalizado = null,
        ?int $idLocker = null,
        ?string $actor = null,
        ?string $motivo = null
    ): SocioCuota {
        if ($montoPersonalizado !== null && $montoPersonalizado < 0) {
            throw new InvalidArgumentException("El monto personalizado no puede ser negativo: {$montoPersonalizado}");
        }

        $socioModel = $socio instanceof Socio ? $socio : Socio::withTrashed()->findOrFail($socio);
        $cuotaModel = $cuota instanceof Cuota ? $cuota : Cuota::findOrFail($cuota);

        return DB::transaction(function () use ($socioModel, $cuotaModel, $montoPersonalizado, $idLocker, $actor, $motivo) {
            $locker = null;
            if ($idLocker !== null) {
                $locker = Locker::where('id_locker', $idLocker)->lockForUpdate()->first();
                if (!$locker) {
                    throw new InvalidArgumentException("El locker #{$idLocker} no existe.");
                }

                $estaEnMantenimiento = $locker->estado_actual === LockersConstants::ENUM_ESTADO_LOCKER[2];
                $ocupadoPorOtroSocio = $locker->estado_actual === LockersConstants::ENUM_ESTADO_LOCKER[1]
                    && (int) $locker->id_socio_actual !== (int) $socioModel->id;

                if ($estaEnMantenimiento || $ocupadoPorOtroSocio) {
                    throw new LogicException("El locker #{$locker->numero} ({$locker->seccion}) no está disponible (estado actual: {$locker->estado_actual}).");
                }
            }

            $socioCuota = SocioCuota::create([
                'id_socio'            => $socioModel->id,
                'id_cuota'            => $cuotaModel->id,
                'id_locker'           => $idLocker,
                'monto_personalizado' => $montoPersonalizado !== null ? round($montoPersonalizado, 2) : null,
                'texto_concepto'      => null,
                'posicion_texto'      => null,
            ]);

            if ($locker !== null && $locker->estado_actual === LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                $miembroSeleccionado = [
                    'id_socio'      => $socioModel->id,
                    'id_integrante' => null,
                    'nombre'        => $socioModel->nombre ?? '',
                    'apellido_p'    => $socioModel->apellido_p ?? '',
                    'apellido_m'    => $socioModel->apellido_m ?? '',
                ];
                $usuarioLocker = mb_substr($actor ?? (auth()->check() ? auth()->user()->name : 'Sistema'), 0, 255);
                $obsLocker = mb_substr($this->resolverMotivo($motivo, "Asignación de cuota fija: {$cuotaModel->descripcion}"), 0, 255);

                $this->lockerService->asignarLocker(
                    (string) $locker->seccion,
                    (string) $locker->numero,
                    $miembroSeleccionado,
                    $usuarioLocker,
                    $obsLocker,
                    $socioCuota->id,
                    false
                );
            }

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA,
                entidadTipo: 'SocioCuota',
                entidadId: $socioCuota->id,
                idSocio: $socioModel->id,
                socioNombre: trim("{$socioModel->nombre} {$socioModel->apellido_p} {$socioModel->apellido_m}"),
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: null,
                datosNuevos: [
                    'id'                  => $socioCuota->id,
                    'id_socio'            => $socioModel->id,
                    'id_cuota'            => $cuotaModel->id,
                    'id_locker'           => $idLocker,
                    'monto_personalizado' => $socioCuota->monto_personalizado,
                    'descripcion_cuota'   => $cuotaModel->descripcion,
                ],
                descripcion: $this->resolverMotivo($motivo, "Asignación de cuota fija: {$cuotaModel->descripcion}")
            );

            return $socioCuota;
        });
    }

    /**
     * Da de baja una cuota fija de un socio. Si está ligada a un casillero y $liberarLocker es true,
     * ejecuta LockerService::bajaLocker para liberar el casillero sin duplicar la auditoría de cuota.
     * Registra auditoría BAJA_CUOTA_FIJA.
     */
    public function darDeBajaCuotaFija(
        int|SocioCuota $socioCuota,
        ?string $motivo = null,
        ?string $actor = null,
        bool $liberarLocker = true
    ): void {
        $sc = $socioCuota instanceof SocioCuota
            ? $socioCuota->loadMissing(['cuota', 'locker'])
            : SocioCuota::with(['cuota', 'locker'])->findOrFail($socioCuota);

        if ($sc->trashed()) {
            throw new LogicException("La cuota fija #{$sc->id} ya se encuentra dada de baja.");
        }

        DB::transaction(function () use ($sc, $motivo, $actor, $liberarLocker) {
            $descripcionCuota = $sc->cuota?->descripcion;

            $datosAnteriores = [
                'id'                  => $sc->id,
                'id_socio'            => $sc->id_socio,
                'id_cuota'            => $sc->id_cuota,
                'descripcion_cuota'   => $descripcionCuota,
                'id_locker'           => $sc->id_locker,
                'monto_personalizado' => $sc->monto_personalizado !== null ? (float) $sc->monto_personalizado : null,
                'texto_concepto'      => $sc->texto_concepto,
                'posicion_texto'      => $sc->posicion_texto,
            ];

            // Si está vinculado a un locker, liberar casillero a través de LockerService sin duplicar BAJA_CUOTA_FIJA
            if ($liberarLocker && $sc->id_locker) {
                $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');
                $this->lockerService->bajaLocker(
                    $sc->id_locker,
                    $nombreActor,
                    $motivo ?? 'Baja de cuota fija vinculada a casillero',
                    auditarBajaCuota: false
                );
            }

            // Asegurar soft-delete de SocioCuota (si bajaLocker no lo eliminó o era cuota sin locker)
            if ($sc->exists && !$sc->trashed()) {
                $sc->delete();
            }

            $sufijoCuota = $descripcionCuota ? " ({$descripcionCuota})" : '';

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA,
                entidadTipo: 'SocioCuota',
                entidadId: $sc->id,
                idSocio: $sc->id_socio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: ['deleted_at' => now()->toDateTimeString()],
                descripcion: $this->resolverMotivo($motivo, "Baja de cuota fija #{$sc->id}{$sufijoCuota}")
            );
        });
    }

    /**
     * Da de baja una colección de cuotas fijas en cascada emitiendo BAJA_CUOTA_FIJA por cada una.
     * Omite de forma segura cuotas que ya estén soft-deleted.
     */
    public function darDeBajaCuotasEnCascada(
        iterable $socioCuotas,
        string $motivoCascada,
        ?string $actor = null,
        bool $liberarLocker = false
    ): int {
        $eliminadas = 0;

        foreach ($socioCuotas as $sc) {
            if (!$sc instanceof SocioCuota) {
                $sc = SocioCuota::with(['cuota', 'locker'])->find($sc);
            }

            if (!$sc || $sc->trashed()) {
                continue;
            }

            $this->darDeBajaCuotaFija($sc, $motivoCascada, $actor, liberarLocker: $liberarLocker);
            $eliminadas++;
        }

        return $eliminadas;
    }

    /**
     * Registra en auditoría ASIGNACION_CUOTA_FIJA para cuotas creadas en cascada
     * (membresías nuevas, reactivaciones, vencimiento de anualidades, etc.).
     */
    public function registrarAuditoriaAsignacionCascada(
        SocioCuota $socioCuota,
        string $motivoCascada,
        ?string $actor = null
    ): void {
        $socioCuota->loadMissing('cuota');
        $socio = Socio::withTrashed()->find($socioCuota->id_socio);
        $socioNombre = $socio ? trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}") : null;
        $descripcionCuota = $socioCuota->cuota?->descripcion;

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA,
            entidadTipo: 'SocioCuota',
            entidadId: $socioCuota->id,
            idSocio: $socioCuota->id_socio,
            socioNombre: $socioNombre,
            idUsuario: auth()->id() ?? null,
            usuarioNombre: $actor,
            datosAnteriores: null,
            datosNuevos: [
                'id'                  => $socioCuota->id,
                'id_socio'            => $socioCuota->id_socio,
                'id_cuota'            => $socioCuota->id_cuota,
                'id_locker'           => $socioCuota->id_locker,
                'monto_personalizado' => $socioCuota->monto_personalizado,
                'descripcion_cuota'   => $descripcionCuota,
            ],
            descripcion: $this->resolverMotivo(
                $motivoCascada,
                'Asignación de cuota fija' . ($descripcionCuota ? ": {$descripcionCuota}" : " #{$socioCuota->id}")
            )
        );
    }

    /**
     * Registra en auditoría CAMBIO_CUOTA_FIJA cuando una cuota de membresía cambia su id_cuota
     * (por ejemplo transición MEN <-> INA).
     */
    public function registrarAuditoriaCambioCuotaCascada(
        SocioCuota $socioCuota,
        int $idCuotaAnterior,
        ?string $descripcionAnterior,
        int $idCuotaNueva,
        ?string $descripcionNueva,
        string $motivoCascada,
        ?string $actor = null
    ): void {
        $socio = Socio::withTrashed()->find($socioCuota->id_socio);
        $socioNombre = $socio ? trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}") : null;

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            entidadTipo: 'SocioCuota',
            entidadId: $socioCuota->id,
            idSocio: $socioCuota->id_socio,
            socioNombre: $socioNombre,
            idUsuario: auth()->id() ?? null,
            usuarioNombre: $actor,
            datosAnteriores: [
                'id'                => $socioCuota->id,
                'id_socio'          => $socioCuota->id_socio,
                'id_cuota'          => $idCuotaAnterior,
                'descripcion_cuota' => $descripcionAnterior,
            ],
            datosNuevos: [
                'id'                => $socioCuota->id,
                'id_socio'          => $socioCuota->id_socio,
                'id_cuota'          => $idCuotaNueva,
                'descripcion_cuota' => $descripcionNueva,
            ],
            descripcion: $motivoCascada
        );
    }

    /**
     * Actualiza el monto base de una cuota del catálogo general.
     * Registra auditoría ACTUALIZACION_MONTO_CUOTA.
     */
    public function actualizarMontoCuota(
        int|Cuota $cuota,
        float $nuevoMonto,
        ?string $actor = null,
        ?string $motivo = null
    ): Cuota {
        if ($nuevoMonto < 0) {
            throw new InvalidArgumentException("El monto de la cuota no puede ser negativo: {$nuevoMonto}");
        }

        $cuotaModel = $cuota instanceof Cuota ? $cuota : Cuota::findOrFail($cuota);

        return DB::transaction(function () use ($cuotaModel, $nuevoMonto, $actor, $motivo) {
            $montoAnterior = (float) $cuotaModel->monto;
            $montoNuevo = round($nuevoMonto, 2);

            if (round($montoAnterior, 2) === $montoNuevo) {
                return $cuotaModel;
            }

            $datosAnteriores = [
                'id'          => $cuotaModel->id,
                'descripcion' => $cuotaModel->descripcion,
                'tipo'        => $cuotaModel->tipo,
                'monto'       => $montoAnterior,
            ];

            $cuotaModel->monto = $montoNuevo;
            $cuotaModel->save();

            $datosNuevos = [
                'id'          => $cuotaModel->id,
                'descripcion' => $cuotaModel->descripcion,
                'tipo'        => $cuotaModel->tipo,
                'monto'       => (float) $cuotaModel->monto,
            ];

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ACTUALIZACION_MONTO_CUOTA,
                entidadTipo: 'Cuota',
                entidadId: $cuotaModel->id,
                idSocio: null,
                socioNombre: null,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: $datosNuevos,
                descripcion: $this->resolverMotivo(
                    $motivo,
                    "Actualización de monto de catálogo para cuota #{$cuotaModel->id} ({$cuotaModel->descripcion}) de \${$montoAnterior} a \${$cuotaModel->monto}"
                )
            );

            return $cuotaModel;
        });
    }

    /**
     * Actualiza descripción, tipo y/o monto de una cuota en el catálogo general.
     * Registra auditoría ACTUALIZACION_MONTO_CUOTA y/o ACTUALIZACION_CUOTA_CATALOGO según los cambios realizados.
     */
    public function actualizarCuotaCatalogo(
        int|Cuota $cuota,
        string $descripcion,
        string $tipo,
        float $monto,
        ?string $actor = null,
        ?string $motivo = null
    ): Cuota {
        if ($monto < 0) {
            throw new InvalidArgumentException("El monto de la cuota no puede ser negativo: {$monto}");
        }

        $descripcionLimpia = trim($descripcion);
        $tipoLimpio = trim($tipo);

        if ($descripcionLimpia === '' || $tipoLimpio === '') {
            throw new InvalidArgumentException("La descripción y el tipo de la cuota son obligatorios.");
        }

        $cuotaModel = $cuota instanceof Cuota ? $cuota : Cuota::findOrFail($cuota);

        return DB::transaction(function () use ($cuotaModel, $descripcionLimpia, $tipoLimpio, $monto, $actor, $motivo) {
            if (round((float) $cuotaModel->monto, 2) !== round($monto, 2)) {
                $cuotaModel = $this->actualizarMontoCuota($cuotaModel, $monto, $actor, $motivo);
            }

            $cambioDescripcion = trim((string) $cuotaModel->descripcion) !== $descripcionLimpia;
            $cambioTipo = trim((string) $cuotaModel->tipo) !== $tipoLimpio;

            if ($cambioDescripcion || $cambioTipo) {
                $datosAnteriores = [
                    'id'          => $cuotaModel->id,
                    'descripcion' => $cuotaModel->descripcion,
                    'tipo'        => $cuotaModel->tipo,
                    'monto'       => (float) $cuotaModel->monto,
                ];

                $cuotaModel->descripcion = $descripcionLimpia;
                $cuotaModel->tipo = $tipoLimpio;
                $cuotaModel->save();

                $datosNuevos = [
                    'id'          => $cuotaModel->id,
                    'descripcion' => $cuotaModel->descripcion,
                    'tipo'        => $cuotaModel->tipo,
                    'monto'       => (float) $cuotaModel->monto,
                ];

                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_ACTUALIZACION_CUOTA_CATALOGO,
                    entidadTipo: 'Cuota',
                    entidadId: $cuotaModel->id,
                    idSocio: null,
                    socioNombre: null,
                    idUsuario: auth()->id() ?? null,
                    usuarioNombre: $actor,
                    datosAnteriores: $datosAnteriores,
                    datosNuevos: $datosNuevos,
                    descripcion: $this->resolverMotivo(
                        $motivo,
                        "Actualización de catálogo para cuota #{$cuotaModel->id}: {$datosAnteriores['descripcion']} ({$datosAnteriores['tipo']}) -> {$cuotaModel->descripcion} ({$cuotaModel->tipo})"
                    )
                );
            }

            return $cuotaModel->fresh();
        });
    }

    /**
     * Modifica el monto personalizado y/o texto de concepto de una cuota fija de un socio.
     * Registra auditoría CAMBIO_CUOTA_FIJA.
     */
    public function actualizarMontoPersonalizado(
        int|SocioCuota $socioCuota,
        ?float $nuevoMonto,
        ?string $textoConcepto = null,
        ?string $posicionTexto = null,
        ?string $actor = null,
        ?string $motivo = null
    ): SocioCuota {
        if ($nuevoMonto !== null && $nuevoMonto < 0) {
            throw new InvalidArgumentException("El monto personalizado no puede ser negativo: {$nuevoMonto}");
        }

        if ($posicionTexto !== null && !in_array($posicionTexto, ['izquierda', 'derecha'], true)) {
            throw new InvalidArgumentException("La posición del texto debe ser 'izquierda' o 'derecha'.");
        }

        $sc = $socioCuota instanceof SocioCuota ? $socioCuota : SocioCuota::findOrFail($socioCuota);

        return DB::transaction(function () use ($sc, $nuevoMonto, $textoConcepto, $posicionTexto, $actor, $motivo) {
            // Normalizar valores previos y nuevos para detectar si hubo cambios reales
            $montoAnterior = $sc->monto_personalizado !== null ? round((float) $sc->monto_personalizado, 2) : null;
            $montoNuevo = $nuevoMonto !== null ? round((float) $nuevoMonto, 2) : null;

            $textoAnterior = ($sc->texto_concepto !== null && trim($sc->texto_concepto) !== '') ? trim($sc->texto_concepto) : null;
            $textoNuevo = ($textoConcepto !== null && trim($textoConcepto) !== '') ? trim($textoConcepto) : null;

            $posicionAnterior = $textoAnterior ? ($sc->posicion_texto ?? 'izquierda') : null;
            $posicionNueva = $textoNuevo ? ($posicionTexto ?? $posicionAnterior ?? 'izquierda') : null;

            $cambioMonto = ($montoAnterior !== $montoNuevo);
            $cambioTexto = ($textoAnterior !== $textoNuevo);
            $cambioPosicion = ($posicionAnterior !== $posicionNueva);

            // Guard: si no hay diferencias entre los valores actuales y nuevos, evitar mutación y auditoría redundante
            if (!$cambioMonto && !$cambioTexto && !$cambioPosicion) {
                return $sc;
            }

            $datosAnteriores = [
                'id'                  => $sc->id,
                'id_socio'            => $sc->id_socio,
                'monto_personalizado' => $montoAnterior,
                'texto_concepto'      => $textoAnterior,
                'posicion_texto'      => $posicionAnterior,
            ];

            $sc->monto_personalizado = $montoNuevo;
            $sc->texto_concepto = $textoNuevo;
            $sc->posicion_texto = $posicionNueva;
            $sc->save();

            $datosNuevos = [
                'id'                  => $sc->id,
                'id_socio'            => $sc->id_socio,
                'monto_personalizado' => $montoNuevo,
                'texto_concepto'      => $textoNuevo,
                'posicion_texto'      => $posicionNueva,
            ];

            $sc->loadMissing('cuota');
            $socio = $sc->socio ?? Socio::withTrashed()->find($sc->id_socio);
            $socioNombre = $socio ? trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}") : null;
            $cuotaDesc = $sc->cuota ? " ({$sc->cuota->descripcion})" : '';

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
                entidadTipo: 'SocioCuota',
                entidadId: $sc->id,
                idSocio: $sc->id_socio,
                socioNombre: $socioNombre,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema'),
                datosAnteriores: $datosAnteriores,
                datosNuevos: $datosNuevos,
                descripcion: $this->resolverMotivo($motivo, "Actualización de tarifa/concepto personalizado para cuota fija #{$sc->id}{$cuotaDesc}")
            );

            return $sc;
        });
    }

    protected function resolverMotivo(?string $motivo, string $porDefecto): string
    {
        return ($motivo !== null && trim($motivo) !== '') ? trim($motivo) : $porDefecto;
    }
}
