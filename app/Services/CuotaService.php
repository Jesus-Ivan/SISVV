<?php

namespace App\Services;

use App\Models\Cuota;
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
     * Registra auditoría ASIGNACION_CUOTA_FIJA.
     */
    public function asignarCuotaFija(
        int|Socio $socio,
        int|Cuota $cuota,
        ?float $montoPersonalizado = null,
        ?int $idLocker = null,
        ?string $actor = null
    ): SocioCuota {
        if ($montoPersonalizado !== null && $montoPersonalizado < 0) {
            throw new InvalidArgumentException("El monto personalizado no puede ser negativo: {$montoPersonalizado}");
        }

        $socioModel = $socio instanceof Socio ? $socio : Socio::withTrashed()->findOrFail($socio);
        $cuotaModel = $cuota instanceof Cuota ? $cuota : Cuota::findOrFail($cuota);

        return DB::transaction(function () use ($socioModel, $cuotaModel, $montoPersonalizado, $idLocker, $actor) {
            $socioCuota = SocioCuota::create([
                'id_socio'            => $socioModel->id,
                'id_cuota'            => $cuotaModel->id,
                'id_locker'           => $idLocker,
                'monto_personalizado' => $montoPersonalizado !== null ? round($montoPersonalizado, 2) : null,
                'texto_concepto'      => null,
                'posicion_texto'      => null,
                'auto_delete'         => false,
            ]);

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
                descripcion: "Asignación de cuota fija: {$cuotaModel->descripcion}"
            );

            return $socioCuota;
        });
    }

    /**
     * Da de baja una cuota fija de un socio. Si está ligada a un casillero,
     * ejecuta LockerService::bajaLocker para liberar el casillero.
     * Registra auditoría BAJA_CUOTA_FIJA.
     */
    public function darDeBajaCuotaFija(
        int|SocioCuota $socioCuota,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $sc = $socioCuota instanceof SocioCuota
            ? $socioCuota
            : SocioCuota::with(['cuota', 'locker'])->findOrFail($socioCuota);

        if ($sc->trashed()) {
            throw new LogicException("La cuota fija #{$sc->id} ya se encuentra dada de baja.");
        }

        DB::transaction(function () use ($sc, $motivo, $actor) {
            $datosAnteriores = [
                'id'                  => $sc->id,
                'id_socio'            => $sc->id_socio,
                'id_cuota'            => $sc->id_cuota,
                'id_locker'           => $sc->id_locker,
                'monto_personalizado' => $sc->monto_personalizado !== null ? (float)$sc->monto_personalizado : null,
                'texto_concepto'      => $sc->texto_concepto,
                'posicion_texto'      => $sc->posicion_texto,
            ];

            // Si está vinculado a un locker, liberar casillero a través de LockerService
            if ($sc->id_locker) {
                $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');
                $this->lockerService->bajaLocker($sc->id_locker, $nombreActor, $motivo ?? 'Baja de cuota fija vinculada a casillero');
            }

            // Asegurar soft-delete de SocioCuota (si bajaLocker no lo eliminó o era cuota sin locker)
            if ($sc->exists && !$sc->trashed()) {
                $sc->delete();
            }

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA,
                entidadTipo: 'SocioCuota',
                entidadId: $sc->id,
                idSocio: $sc->id_socio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: ['deleted_at' => now()->toDateTimeString()],
                descripcion: $motivo ?? "Baja de cuota fija #{$sc->id}"
            );
        });
    }

    /**
     * Actualiza el monto base de una cuota del catálogo general.
     * Registra auditoría ACTUALIZACION_MONTO_CUOTA.
     */
    public function actualizarMontoCuota(
        int|Cuota $cuota,
        float $nuevoMonto,
        ?string $actor = null
    ): Cuota {
        if ($nuevoMonto < 0) {
            throw new InvalidArgumentException("El monto de la cuota no puede ser negativo: {$nuevoMonto}");
        }

        $cuotaModel = $cuota instanceof Cuota ? $cuota : Cuota::findOrFail($cuota);

        return DB::transaction(function () use ($cuotaModel, $nuevoMonto, $actor) {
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
                descripcion: "Actualización de monto de catálogo para cuota #{$cuotaModel->id} ({$cuotaModel->descripcion}) de \${$montoAnterior} a \${$cuotaModel->monto}"
            );

            return $cuotaModel;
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
        ?string $actor = null
    ): SocioCuota {
        if ($nuevoMonto !== null && $nuevoMonto < 0) {
            throw new InvalidArgumentException("El monto personalizado no puede ser negativo: {$nuevoMonto}");
        }

        if ($posicionTexto !== null && !in_array($posicionTexto, ['izquierda', 'derecha'], true)) {
            throw new InvalidArgumentException("La posición del texto debe ser 'izquierda' o 'derecha'.");
        }

        $sc = $socioCuota instanceof SocioCuota ? $socioCuota : SocioCuota::findOrFail($socioCuota);

        return DB::transaction(function () use ($sc, $nuevoMonto, $textoConcepto, $posicionTexto, $actor) {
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
                descripcion: "Actualización de tarifa/concepto personalizado para cuota fija #{$sc->id}{$cuotaDesc}"
            );

            return $sc;
        });
    }
}
