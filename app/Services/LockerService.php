<?php

namespace App\Services;

use App\Constants\LockersConstants;
use App\Models\DetalleAnualidad;
use App\Models\HistorialAsignacionLocker;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\MovimientoLocker;
use App\Models\Socio;
use App\Models\SocioCuota;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LockerService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
    }

    /**
     * Asigna un locker disponible a un socio, actualiza la cuota y registra el historial y auditoría.
     */
    public function asignarLocker(
        string $seccion,
        string $numero,
        array $miembroSeleccionado,
        string $usuario,
        ?string $observaciones = null,
        ?int $id_cuota = null,
        bool $is_anual = false
    ): ?Locker {
        return DB::transaction(function () use ($seccion, $numero, $miembroSeleccionado, $usuario, $observaciones, $id_cuota, $is_anual) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones);

            // Bloqueo de fila para evitar que dos usuarios asignen el mismo locker al mismo tiempo
            $locker = Locker::where([
                ['seccion', '=', $seccion],
                ['numero', '=', $numero],
            ])
                ->lockForUpdate()
                ->firstOrFail();

            if ($locker->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                throw new Exception("El locker #{$locker->numero} ({$locker->seccion}) no está disponible.");
            }

            $estadoAnterior = $locker->estado_actual;
            $idSocio = isset($miembroSeleccionado['id_socio']) ? (int) $miembroSeleccionado['id_socio'] : null;
            $idIntegrante = isset($miembroSeleccionado['id_integrante']) ? (int) $miembroSeleccionado['id_integrante'] : null;
            $nombreMiembro = trim(implode(' ', [
                $miembroSeleccionado['nombre'] ?? '',
                $miembroSeleccionado['apellido_p'] ?? '',
                $miembroSeleccionado['apellido_m'] ?? '',
            ]));
            if ($nombreMiembro === '') {
                $nombreMiembro = $this->resolverNombreTitular(null, $idSocio, $idIntegrante);
            }

            // 1. Cambiar estado actual del locker
            $locker->update([
                'estado_actual'        => LockersConstants::ENUM_ESTADO_LOCKER[1],
                'id_socio_actual'      => $idSocio,
                'id_integrante_actual' => $idIntegrante,
                'observaciones'        => $obsSanitizada,
            ]);

            // 2. Actualizar la cuota mensual activa o anualidad
            $cuota = $is_anual
                ? DetalleAnualidad::find($id_cuota)
                : SocioCuota::find($id_cuota);

            if ($cuota) {
                $cuota->id_locker = $locker->id_locker;
                $cuota->save();
            }

            // 3. Iniciar registro de ocupación temporal
            HistorialAsignacionLocker::create([
                'id_locker'     => $locker->id_locker,
                'id_socio'      => $idSocio,
                'nombre'        => $nombreMiembro,
                'observaciones' => $obsSanitizada,
                'fecha_inicio'  => now(),
                'fecha_fin'     => null,
            ]);

            // 4. Registrar movimiento operativo de locker
            MovimientoLocker::create([
                'id_locker'        => $locker->id_locker,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreMiembro,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[0],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada,
            ]);

            // 5. Registrar en bitácora global de auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ASIGNACION_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $locker->id_locker,
                idSocio: $idSocio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: [
                    'estado_actual'        => $estadoAnterior,
                    'id_socio_actual'      => null,
                    'id_integrante_actual' => null,
                ],
                datosNuevos: [
                    'estado_actual'        => $locker->estado_actual,
                    'seccion'              => $locker->seccion,
                    'numero'               => $locker->numero,
                    'id_socio_actual'      => $idSocio,
                    'id_integrante_actual' => $idIntegrante,
                ],
                descripcion: $obsSanitizada ?? "Asignación de locker #{$locker->numero} ({$locker->seccion}) a {$nombreMiembro}"
            );

            return $locker;
        });
    }

    /**
     * Asigna un locker disponible sin necesidad de una cuota mensual.
     */
    public function asignarLockerExcep(
        string $id_locker,
        string $usuario,
        ?string $observaciones = null,
    ): ?Locker {
        return DB::transaction(function () use ($id_locker, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones);

            $locker = Locker::where('id_locker', $id_locker)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locker->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                throw new Exception("El locker #{$locker->numero} ({$locker->seccion}) no está disponible.");
            }

            $estadoAnterior = $locker->estado_actual;

            // 1. Cambiar estado actual del locker
            $locker->update([
                'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[1],
                'observaciones' => $obsSanitizada,
            ]);

            // 2. Iniciar registro de ocupación temporal
            HistorialAsignacionLocker::create([
                'id_locker'     => $locker->id_locker,
                'observaciones' => $locker->observaciones,
                'fecha_inicio'  => now(),
                'fecha_fin'     => null,
            ]);

            // 3. Registrar movimiento operativo de locker
            MovimientoLocker::create([
                'id_locker'        => $locker->id_locker,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[0],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada,
            ]);

            // 4. Registrar en bitácora global de auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ASIGNACION_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $locker->id_locker,
                idSocio: null,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: ['estado_actual' => $estadoAnterior],
                datosNuevos: [
                    'estado_actual' => $locker->estado_actual,
                    'seccion'       => $locker->seccion,
                    'numero'        => $locker->numero,
                    'excepcional'   => true,
                ],
                descripcion: $obsSanitizada ?? "Asignación excepcional de locker #{$locker->numero} ({$locker->seccion})"
            );

            return $locker;
        });
    }

    /**
     * Transfiere la ocupación y cuota de un socio desde un locker origen hacia un locker destino.
     * Mantiene el nombre del socio o integrante de origen (tolerante a ausencia de historial abierto).
     */
    public function transferirLocker(
        int $idLockerOrigen,
        int $idLockerDestino,
        string $usuario,
        ?string $observaciones = null
    ): array {
        return DB::transaction(function () use ($idLockerOrigen, $idLockerDestino, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones);

            $lockerOrigen = Locker::where('id_locker', $idLockerOrigen)->lockForUpdate()->firstOrFail();
            $lockerDestino = Locker::where('id_locker', $idLockerDestino)->lockForUpdate()->firstOrFail();

            if ($lockerOrigen->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[1]) {
                throw new Exception("El locker origen #{$lockerOrigen->numero} no está ocupado.");
            }

            if ($lockerDestino->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                throw new Exception("El locker destino #{$lockerDestino->numero} no está disponible.");
            }

            $idSocio = $lockerOrigen->id_socio_actual;
            $idIntegrante = $lockerOrigen->id_integrante_actual;

            $cuotaOrigen = SocioCuota::where('id_socio', $idSocio)
                ->where('id_locker', $idLockerOrigen)
                ->lockForUpdate()
                ->first();

            $monto = $cuotaOrigen ? $cuotaOrigen->monto_personalizado : 200.00;

            // ==========================================
            // A. PROCESAR BAJA EN LOCKER ORIGEN
            // ==========================================
            $lockerOrigen->update([
                'estado_actual'        => LockersConstants::ENUM_ESTADO_LOCKER[0],
                'id_socio_actual'      => null,
                'id_integrante_actual' => null,
                'observaciones'        => null,
            ]);

            $historialAsignacionOrigen = HistorialAsignacionLocker::where('id_locker', $idLockerOrigen)
                ->where('id_socio', $idSocio)
                ->whereNull('fecha_fin')
                ->first();

            if ($historialAsignacionOrigen) {
                $historialAsignacionOrigen->fecha_fin = now();
                $historialAsignacionOrigen->save();
            } else {
                Log::channel('sistemas')->warning(
                    'LockerService::transferirLocker: no se encontró historial abierto para locker origen; se continúa de forma segura.',
                    ['id_locker' => $idLockerOrigen, 'id_socio' => $idSocio]
                );
            }

            $nombreTitular = $this->resolverNombreTitular($historialAsignacionOrigen, $idSocio, $idIntegrante);

            MovimientoLocker::create([
                'id_locker'        => $idLockerOrigen,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreTitular,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[3],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada ?? "Transferencia al locker #{$lockerDestino->numero} ({$lockerDestino->seccion}).",
            ]);

            // ==========================================
            // B. PROCESAR ALTA EN LOCKER DESTINO
            // ==========================================
            $lockerDestino->update([
                'estado_actual'        => LockersConstants::ENUM_ESTADO_LOCKER[1],
                'id_socio_actual'      => $idSocio,
                'id_integrante_actual' => $idIntegrante,
                'observaciones'        => $obsSanitizada,
            ]);

            HistorialAsignacionLocker::create([
                'id_locker'     => $idLockerDestino,
                'id_socio'      => $idSocio,
                'nombre'        => $nombreTitular,
                'observaciones' => $obsSanitizada,
                'fecha_inicio'  => now(),
                'fecha_fin'     => null,
            ]);

            if (!is_null($cuotaOrigen)) {
                $cuotaOrigen->update([
                    'id_socio'            => $idSocio,
                    'monto_personalizado' => $monto,
                    'id_locker'           => $idLockerDestino,
                ]);
            }

            MovimientoLocker::create([
                'id_locker'        => $idLockerDestino,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreTitular,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[2],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada ?? "Transferencia desde el locker #{$lockerOrigen->numero} ({$lockerOrigen->seccion}).",
            ]);

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_TRANSFERENCIA_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $lockerOrigen->id_locker,
                idSocio: $idSocio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: [
                    'id_locker' => $idLockerOrigen,
                    'seccion'   => $lockerOrigen->seccion,
                    'numero'    => $lockerOrigen->numero,
                ],
                datosNuevos: [
                    'id_locker' => $idLockerDestino,
                    'seccion'   => $lockerDestino->seccion,
                    'numero'    => $lockerDestino->numero,
                ],
                descripcion: $obsSanitizada ?? "Transferencia de locker #{$lockerOrigen->numero} ({$lockerOrigen->seccion}) a #{$lockerDestino->numero} ({$lockerDestino->seccion})"
            );

            return [
                'origen'  => $lockerOrigen,
                'destino' => $lockerDestino,
            ];
        });
    }

    /**
     * Desasigna un locker, desactiva la cuota mensual y cierra la línea de tiempo (null-safe).
     */
    public function bajaLocker(
        int $idLocker,
        string $usuario,
        ?string $observaciones = null
    ): Locker {
        return DB::transaction(function () use ($idLocker, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones);

            $locker = Locker::where('id_locker', $idLocker)->lockForUpdate()->firstOrFail();

            if ($locker->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[1]) {
                throw new Exception("El locker #{$locker->numero} no está ocupado.");
            }

            $estadoAnterior = $locker->estado_actual;
            $idSocio = $locker->id_socio_actual;
            $idIntegrantePrevio = $locker->id_integrante_actual;

            // 1. Liberar el locker
            $locker->update([
                'estado_actual'        => LockersConstants::ENUM_ESTADO_LOCKER[0],
                'id_socio_actual'      => null,
                'id_integrante_actual' => null,
                'observaciones'        => null,
            ]);

            // 2. Cerrar historial de ocupación si existe
            $historialAsignacion = HistorialAsignacionLocker::where('id_locker', $idLocker)
                ->where('id_socio', $idSocio)
                ->whereNull('fecha_fin')
                ->first();

            if ($historialAsignacion) {
                $historialAsignacion->fecha_fin = now();
                $historialAsignacion->save();
            } else {
                Log::channel('sistemas')->warning(
                    'LockerService::bajaLocker: no se encontró historial abierto para el locker; se continúa la baja de forma segura.',
                    ['id_locker' => $idLocker, 'id_socio' => $idSocio]
                );
            }

            $nombreTitular = $this->resolverNombreTitular($historialAsignacion, $idSocio, $idIntegrantePrevio);

            // 3. Desactivar/eliminar cuota recurrente vinculada
            if ($idSocio) {
                SocioCuota::where('id_socio', $idSocio)
                    ->where('id_locker', $idLocker)
                    ->delete();
            }

            // 4. Registrar movimiento operativo de locker
            MovimientoLocker::create([
                'id_locker'        => $idLocker,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreTitular,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[1],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada ?? 'Baja de locker efectuada',
            ]);

            // 5. Registrar en bitácora global de auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $idLocker,
                idSocio: $idSocio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: [
                    'estado_actual'        => $estadoAnterior,
                    'id_socio_actual'      => $idSocio,
                    'id_integrante_actual' => $idIntegrantePrevio,
                    'seccion'              => $locker->seccion,
                    'numero'               => $locker->numero,
                ],
                datosNuevos: [
                    'estado_actual'        => $locker->estado_actual,
                    'id_socio_actual'      => null,
                    'id_integrante_actual' => null,
                ],
                descripcion: $obsSanitizada ?? "Baja de locker #{$locker->numero} ({$locker->seccion})"
            );

            return $locker;
        });
    }

    /**
     * Envía un locker a mantenimiento asegurando que no esté ocupado.
     */
    public function mandarAMantenimiento(
        int $idLocker,
        string $usuario,
        ?string $observaciones = null
    ): Locker {
        return DB::transaction(function () use ($idLocker, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones) ?? 'Locker puesto en mantenimiento.';

            $locker = Locker::where('id_locker', $idLocker)->lockForUpdate()->firstOrFail();

            if ($locker->estado_actual === LockersConstants::ENUM_ESTADO_LOCKER[1]) {
                throw new Exception("No es posible enviar a mantenimiento un locker que se encuentra ocupado. Procese una baja primero.");
            }

            $estadoAnterior = $locker->estado_actual;

            $locker->update([
                'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[2],
                'observaciones' => $obsSanitizada,
            ]);

            MovimientoLocker::create([
                'id_locker'        => $idLocker,
                'id_socio'         => null,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[4],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada,
            ]);

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_MANTENIMIENTO_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $idLocker,
                idSocio: null,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: ['estado_actual' => $estadoAnterior],
                datosNuevos: [
                    'estado_actual' => $locker->estado_actual,
                    'seccion'       => $locker->seccion,
                    'numero'        => $locker->numero,
                ],
                descripcion: $obsSanitizada
            );

            return $locker;
        });
    }

    /**
     * Retorna un locker en mantenimiento a estado disponible.
     */
    public function salirDeMantenimiento(int $idLocker, string $usuario, ?string $observaciones): Locker
    {
        return DB::transaction(function () use ($idLocker, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsSanitizada = $this->sanitizarObservaciones($observaciones);

            $locker = Locker::where('id_locker', $idLocker)->lockForUpdate()->firstOrFail();

            if ($locker->estado_actual !== LockersConstants::ENUM_ESTADO_LOCKER[2]) {
                throw new Exception("El locker #{$locker->numero} no está en mantenimiento.");
            }

            $estadoAnterior = $locker->estado_actual;

            $locker->update([
                'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
                'observaciones' => null,
            ]);

            MovimientoLocker::create([
                'id_locker'        => $idLocker,
                'id_socio'         => null,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[5],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsSanitizada,
            ]);

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_MANTENIMIENTO_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $idLocker,
                idSocio: null,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: ['estado_actual' => $estadoAnterior],
                datosNuevos: [
                    'estado_actual' => $locker->estado_actual,
                    'seccion'       => $locker->seccion,
                    'numero'        => $locker->numero,
                ],
                descripcion: $obsSanitizada ?? "Salida de mantenimiento del locker #{$locker->numero} ({$locker->seccion})"
            );

            return $locker;
        });
    }

    /**
     * Remueve el integrante del locker, dejando únicamente al socio titular (null-safe).
     */
    public function removerIntegrante(int $idLocker, string $usuario, ?string $observaciones = null): Locker
    {
        return DB::transaction(function () use ($idLocker, $usuario, $observaciones) {
            $usuarioSanitizado = $this->sanitizarUsuario($usuario);
            $obsLimpia = $this->sanitizarObservaciones($observaciones) ?? 'DESDE: RECEPCION -> SOCIOS -> EDITAR';

            $locker = Locker::with('socio')
                ->where('id_locker', $idLocker)
                ->lockForUpdate()
                ->firstOrFail();

            if ($locker->estado_actual == LockersConstants::ENUM_ESTADO_LOCKER[0]) {
                throw new Exception("El locker #{$locker->numero} ya está disponible.");
            }
            if (!$locker->id_integrante_actual) {
                return $locker;
            }

            $idSocio = $locker->id_socio_actual;
            $idIntegrantePrevio = $locker->id_integrante_actual;
            $nombreSocio = $locker->socio
                ? trim("{$locker->socio->nombre} {$locker->socio->apellido_p} {$locker->socio->apellido_m}")
                : ($idSocio ? "Socio #{$idSocio}" : 'Socio titular');

            // 1. Eliminar el integrante actual del locker
            $locker->update([
                'id_integrante_actual' => null,
            ]);

            // 2. Cerrar el historial de ocupación si existe
            $historialAsignacionOrigen = HistorialAsignacionLocker::where('id_locker', $idLocker)
                ->where('id_socio', $idSocio)
                ->whereNull('fecha_fin')
                ->first();

            if ($historialAsignacionOrigen) {
                $historialAsignacionOrigen->fecha_fin = now();
                $historialAsignacionOrigen->save();
            } else {
                Log::channel('sistemas')->warning(
                    'LockerService::removerIntegrante: no se encontró historial abierto para el locker; se continúa de forma segura.',
                    ['id_locker' => $idLocker, 'id_socio' => $idSocio, 'id_integrante' => $idIntegrantePrevio]
                );
            }

            $nombreAnterior = $this->resolverNombreTitular($historialAsignacionOrigen, $idSocio, $idIntegrantePrevio);
            $obsHistorial = $historialAsignacionOrigen?->observaciones ?? $obsLimpia;

            MovimientoLocker::create([
                'id_locker'        => $idLocker,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreAnterior,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[1],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsLimpia,
            ]);

            // 3. Registrar nueva asignación a nombre del socio titular
            HistorialAsignacionLocker::create([
                'id_locker'     => $idLocker,
                'id_socio'      => $idSocio,
                'nombre'        => $nombreSocio,
                'observaciones' => $obsHistorial,
                'fecha_inicio'  => now(),
                'fecha_fin'     => null,
            ]);

            MovimientoLocker::create([
                'id_locker'        => $idLocker,
                'id_socio'         => $idSocio,
                'nombre'           => $nombreSocio,
                'tipo_movimiento'  => LockersConstants::ENUM_MOVIMIENTOS_LOCKER[0],
                'fecha_movimiento' => now(),
                'usuario_sistema'  => $usuarioSanitizado,
                'observaciones'    => $obsLimpia,
            ]);

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_LOCKER,
                entidadTipo: 'Locker',
                entidadId: $idLocker,
                idSocio: $idSocio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $usuarioSanitizado,
                datosAnteriores: [
                    'id_locker'            => $idLocker,
                    'id_socio_actual'      => $idSocio,
                    'id_integrante_actual' => $idIntegrantePrevio,
                    'nombre_asignado'      => $nombreAnterior,
                ],
                datosNuevos: [
                    'id_locker'            => $idLocker,
                    'id_socio_actual'      => $idSocio,
                    'id_integrante_actual' => null,
                    'nombre_asignado'      => $nombreSocio,
                ],
                descripcion: $obsLimpia
            );

            return $locker;
        });
    }

    protected function sanitizarUsuario(string $usuario): string
    {
        $limpio = trim($usuario);
        return mb_substr($limpio !== '' ? $limpio : 'Sistema', 0, 50);
    }

    protected function sanitizarObservaciones(?string $observaciones): ?string
    {
        if ($observaciones === null || trim($observaciones) === '') {
            return null;
        }

        return mb_substr(trim($observaciones), 0, 255);
    }

    protected function resolverNombreTitular(
        ?HistorialAsignacionLocker $historial,
        ?int $idSocio,
        ?int $idIntegrante = null
    ): string {
        if ($historial && trim((string) $historial->nombre) !== '') {
            return trim((string) $historial->nombre);
        }

        if ($idIntegrante) {
            $integrante = IntegrantesSocio::withTrashed()->find($idIntegrante);
            if ($integrante) {
                $nombre = trim("{$integrante->nombre_integrante} {$integrante->apellido_p_integrante} {$integrante->apellido_m_integrante}");
                if ($nombre !== '') {
                    return $nombre;
                }
            }
        }

        if ($idSocio) {
            $socio = Socio::withTrashed()->find($idSocio);
            if ($socio) {
                $nombre = trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}");
                if ($nombre !== '') {
                    return $nombre;
                }
            }

            return "Socio #{$idSocio}";
        }

        return 'Sin titular';
    }
}
