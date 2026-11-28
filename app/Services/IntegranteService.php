<?php

namespace App\Services;

use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class IntegranteService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null,
        protected ?LockerService $lockerService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
        $this->lockerService = $lockerService ?? app(LockerService::class);
    }

    /**
     * Registra un nuevo integrante familiar para un socio:
     * - Crea registro en integrantes_socios.
     * - Registra auditoría REGISTRO_INTEGRANTE.
     */
    public function registrar(
        int|Socio $socio,
        array $datos,
        ?string $actor = null
    ): IntegrantesSocio {
        $socioModel = $socio instanceof Socio
            ? $socio
            : Socio::withTrashed()->findOrFail($socio);

        $nombre = trim($datos['nombre_integrante'] ?? '');
        $apellidoP = trim($datos['apellido_p_integrante'] ?? '');

        if ($nombre === '') {
            throw new InvalidArgumentException("El nombre del integrante es obligatorio.");
        }

        return DB::transaction(function () use ($socioModel, $datos, $nombre, $apellidoP, $actor) {
            $integrante = IntegrantesSocio::create([
                'id_socio'              => $socioModel->id,
                'nombre_integrante'     => $nombre,
                'apellido_p_integrante' => $apellidoP !== '' ? $apellidoP : null,
                'apellido_m_integrante' => $datos['apellido_m_integrante'] ?? null,
                'img_path_integrante'   => $datos['img_path_integrante'] ?? null,
                'fecha_nac'             => $datos['fecha_nac'] ?? null,
                'parentesco'            => $datos['parentesco'] ?? null,
                'tel_integrante'        => $datos['tel_integrante'] ?? null,
            ]);

            $nombreCompleto = trim("{$integrante->nombre_integrante} {$integrante->apellido_p_integrante} {$integrante->apellido_m_integrante}");
            $socioNombre = trim("{$socioModel->nombre} {$socioModel->apellido_p} {$socioModel->apellido_m}");

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE,
                entidadTipo: 'IntegrantesSocio',
                entidadId: $integrante->id,
                idSocio: $socioModel->id,
                socioNombre: $socioNombre,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: null,
                datosNuevos: [
                    'id'                => $integrante->id,
                    'id_socio'          => $socioModel->id,
                    'nombre_completo'   => $nombreCompleto,
                    'parentesco'        => $integrante->parentesco,
                    'fecha_nac'         => $integrante->fecha_nac,
                ],
                descripcion: "Registro de integrante: {$nombreCompleto} ({$integrante->parentesco})"
            );

            return $integrante;
        });
    }

    /**
     * Da de baja a un integrante:
     * - Desvincula casillero asignado vía LockerService::removerIntegrante.
     * - Aplica soft delete al modelo IntegrantesSocio.
     * - Registra auditoría ELIMINACION_INTEGRANTE.
     */
    public function darDeBaja(
        int|IntegrantesSocio $integrante,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $integranteModel = $integrante instanceof IntegrantesSocio
            ? $integrante
            : IntegrantesSocio::findOrFail($integrante);

        if ($integranteModel->trashed()) {
            throw new LogicException("El integrante #{$integranteModel->id} ya se encuentra dado de baja.");
        }

        DB::transaction(function () use ($integranteModel, $motivo, $actor) {
            $nombreActor = $actor ?? (auth()->check() ? auth()->user()->name : 'Sistema');
            $nombreCompleto = trim("{$integranteModel->nombre_integrante} {$integranteModel->apellido_p_integrante} {$integranteModel->apellido_m_integrante}");

            $datosAnteriores = [
                'id'              => $integranteModel->id,
                'id_socio'        => $integranteModel->id_socio,
                'nombre_completo' => $nombreCompleto,
                'parentesco'      => $integranteModel->parentesco,
            ];

            // 1. Liberar casilleros asignados a este integrante
            $descripcionMotivo = ($motivo !== null && trim($motivo) !== '')
                ? trim($motivo)
                : "Baja de integrante: {$nombreCompleto}";

            $lockers = Locker::where('id_integrante_actual', $integranteModel->id)->get();
            foreach ($lockers as $locker) {
                $this->lockerService->removerIntegrante($locker->id_locker, $nombreActor, $descripcionMotivo);
            }

            // 2. Soft delete del integrante
            $integranteModel->delete();

            // 3. Registrar auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
                entidadTipo: 'IntegrantesSocio',
                entidadId: $integranteModel->id,
                idSocio: $integranteModel->id_socio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: ['deleted_at' => now()->toDateTimeString()],
                descripcion: $descripcionMotivo
            );
        });
    }

    /**
     * Restaura a un integrante eliminado suavemente:
     * - Ejecuta restore() sobre IntegrantesSocio.
     * - Registra auditoría REACTIVACION_INTEGRANTE.
     */
    public function reactivar(
        int|IntegrantesSocio $integrante,
        ?string $actor = null,
        ?string $motivo = null
    ): IntegrantesSocio {
        $integranteModel = $integrante instanceof IntegrantesSocio
            ? $integrante
            : IntegrantesSocio::withTrashed()->findOrFail($integrante);

        return DB::transaction(function () use ($integranteModel, $actor, $motivo) {
            $deletedAtPrevio = $integranteModel->deleted_at?->toDateTimeString();

            if ($integranteModel->trashed()) {
                $integranteModel->restore();
            }

            $nombreCompleto = trim("{$integranteModel->nombre_integrante} {$integranteModel->apellido_p_integrante} {$integranteModel->apellido_m_integrante}");
            $descripcionMotivo = ($motivo !== null && trim($motivo) !== '')
                ? trim($motivo)
                : "Reactivación de integrante: {$nombreCompleto}";

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_REACTIVACION_INTEGRANTE,
                entidadTipo: 'IntegrantesSocio',
                entidadId: $integranteModel->id,
                idSocio: $integranteModel->id_socio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: ['deleted_at' => $deletedAtPrevio],
                datosNuevos: ['deleted_at' => null],
                descripcion: $descripcionMotivo
            );

            return $integranteModel->fresh();
        });
    }
}
