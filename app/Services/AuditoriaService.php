<?php

namespace App\Services;

use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\UserPermisos;
use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AuditoriaService
{
    // =========================================================================
    // Contexto de Ejecución Automatizada / Programada (R3, F8, F9)
    // =========================================================================
    protected static ?string $contextoOrigen = null;
    protected static ?string $contextoDepartamento = null;
    protected static ?int $contextoUsuarioId = null;

    /**
     * Establece el contexto de auditoría forzado (para colas y scheduler).
     */
    public static function setContexto(?string $origen, ?string $departamento = null, ?int $usuarioId = null): void
    {
        self::$contextoOrigen = $origen;
        self::$contextoDepartamento = $departamento;
        self::$contextoUsuarioId = $usuarioId;
    }

    /**
     * Limpia el contexto de auditoría forzado.
     */
    public static function limpiarContexto(): void
    {
        self::$contextoOrigen = null;
        self::$contextoDepartamento = null;
        self::$contextoUsuarioId = null;
    }

    /**
     * Ejecuta un callback asegurando que todos los registros de auditoría
     * generados durante su ejecución tengan origen = 'PROGRAMADO' y departamento = 'SIS'.
     *
     * @param callable $callback
     * @param int|null $idUsuarioCreador Usuario creador/ejecutor a propagar si no hay sesión activa
     * @return mixed
     */
    public static function ejecutarComoProgramado(callable $callback, ?int $idUsuarioCreador = null): mixed
    {
        self::setContexto(
            MovimientoAuditoria::ORIGEN_PROGRAMADO,
            MovimientoAuditoria::DEPTO_SISTEMAS,
            $idUsuarioCreador
        );
        try {
            return $callback();
        } finally {
            self::limpiarContexto();
        }
    }

    /**
     * Registra un movimiento en la bitácora de auditoría de forma atómica y segura.
     *
     * @param string $tipoMovimiento Constante de MovimientoAuditoria::TIPO_*
     * @param string $entidadTipo Tipo de entidad afectada (ej. 'Socio', 'IntegrantesSocio')
     * @param string|int $entidadId ID o clave primaria de la entidad afectada
     * @param int|null $idSocio ID del socio afectado (null si es catálogo general)
     * @param string|null $socioNombre Nombre del socio (auto-detectado si es null y se pasa idSocio)
     * @param int|null $idUsuario ID del usuario que ejecuta la acción (null en jobs/queue)
     * @param string|null $usuarioNombre Nombre del usuario o 'Sistema / Queue Job'
     * @param string|null $departamento Clave del departamento ('RECEP', 'SIS', 'JOB_AUTOMATICO')
     * @param string|null $origen 'MANUAL' o 'PROGRAMADO' (auto-detectado según auth/contexto)
     * @param array|null $datosAnteriores Snapshot previo de la entidad
     * @param array|null $datosNuevos Snapshot posterior de la entidad
     * @param string|null $descripcion Explicación o motivo del movimiento
     * @return MovimientoAuditoria
     * @throws InvalidArgumentException|\Throwable
     */
    public function registrarMovimiento(
        string $tipoMovimiento,
        string $entidadTipo,
        string|int $entidadId,
        ?int $idSocio = null,
        ?string $socioNombre = null,
        ?int $idUsuario = null,
        ?string $usuarioNombre = null,
        ?string $departamento = null,
        ?string $origen = null,
        ?array $datosAnteriores = null,
        ?array $datosNuevos = null,
        ?string $descripcion = null
    ): MovimientoAuditoria {
        // 1. Validar tipo de movimiento
        if (!in_array($tipoMovimiento, MovimientoAuditoria::TIPOS_VALIDOS, true)) {
            throw new InvalidArgumentException("El tipo de movimiento '{$tipoMovimiento}' no es válido.");
        }

        // 2. Resolver Origen (MANUAL vs PROGRAMADO)
        if ($origen === null) {
            $origen = self::$contextoOrigen ?? ((auth()->check())
                ? MovimientoAuditoria::ORIGEN_MANUAL
                : MovimientoAuditoria::ORIGEN_PROGRAMADO);
        } elseif (!in_array($origen, MovimientoAuditoria::ORIGENES_VALIDOS, true)) {
            throw new InvalidArgumentException("El origen '{$origen}' no es válido. Debe ser MANUAL o PROGRAMADO.");
        }

        // 3. Resolver Usuario (id_usuario, usuario_nombre)
        if ($idUsuario === null && self::$contextoUsuarioId !== null) {
            $idUsuario = self::$contextoUsuarioId;
        }

        if ($usuarioNombre === null) {
            if (auth()->check()) {
                $user = auth()->user();
                $idUsuario = $idUsuario ?? $user->id;
                $usuarioNombre = $user->name ?? 'Usuario Sistema';
            } else {
                $idUsuario = $idUsuario ?? self::$contextoUsuarioId;
                $usuarioNombre = 'Sistema / Queue Job';
            }
        }

        // 4. Resolver Departamento
        if ($departamento === null) {
            if (self::$contextoDepartamento !== null) {
                $departamento = self::$contextoDepartamento;
            } elseif (!auth()->check()) {
                $departamento = MovimientoAuditoria::DEPTO_JOB_AUTOMATICO;
            } else {
                $departamento = $this->resolverDepartamentoActual($idUsuario);
            }
        }

        // 5. Resolver Nombre del Socio si se omitió pero se indicó idSocio
        if ($socioNombre === null && $idSocio !== null) {
            $socio = Socio::withTrashed()->find($idSocio);
            if ($socio) {
                $socioNombre = trim("{$socio->nombre} {$socio->apellido_p} {$socio->apellido_m}");
            }
        }

        // 6. Sanitizar payloads JSON para evitar fugas de contraseñas, blobs o UTF-8 corrupto
        $datosAnterioresSanitizados = $this->sanitizarPayload($datosAnteriores);
        $datosNuevosSanitizados     = $this->sanitizarPayload($datosNuevos);

        // 7. Preparar atributos de auditoría
        $payload = [
            'tipo_movimiento'  => $tipoMovimiento,
            'entidad_tipo'     => $entidadTipo,
            'entidad_id'       => (string) $entidadId,
            'id_socio'         => $idSocio,
            'socio_nombre'     => $socioNombre,
            'id_usuario'       => $idUsuario,
            'usuario_nombre'   => $usuarioNombre,
            'departamento'     => $departamento,
            'origen'           => $origen,
            'datos_anteriores' => $datosAnterioresSanitizados,
            'datos_nuevos'     => $datosNuevosSanitizados,
            'descripcion'      => $descripcion,
        ];

        // 8. Persistencia segura bajo transacción (atómica y compatible con savepoints existentes)
        return DB::transaction(function () use ($payload) {
            return MovimientoAuditoria::create($payload);
        });
    }

    /**
     * Detección contextual del departamento basado en la ruta HTTP o los permisos del usuario.
     */
    protected function resolverDepartamentoActual(?int $idUsuario): string
    {
        $mapaSegmentos = [
            'sistemas'       => MovimientoAuditoria::DEPTO_SISTEMAS,
            'recepcion'      => MovimientoAuditoria::DEPTO_RECEPCION,
            'administracion' => MovimientoAuditoria::DEPTO_ADMINISTRACION,
            'almacen'        => MovimientoAuditoria::DEPTO_ALMACEN,
            'lockers'        => MovimientoAuditoria::DEPTO_LOCKERS,
            'pv'             => MovimientoAuditoria::DEPTO_PUNTOS_VENTA,
            'cocina'         => MovimientoAuditoria::DEPTO_COCINA,
            'acceso'         => MovimientoAuditoria::DEPTO_ACCESO,
            'portico'        => MovimientoAuditoria::DEPTO_PORTICO,
        ];

        if (request()) {
            $firstSegment = strtolower((string) request()->segment(1));

            if ($firstSegment && isset($mapaSegmentos[$firstSegment])) {
                return $mapaSegmentos[$firstSegment];
            }

            // En Livewire 3 las acciones llegan vía POST /livewire/update; inferir módulo desde Referer
            $referer = request()->headers->get('referer');
            if (is_string($referer) && trim($referer) !== '') {
                $refererPath = (string) parse_url($referer, PHP_URL_PATH);
                $refererSegment = strtolower(explode('/', trim($refererPath, '/'))[0] ?? '');
                if ($refererSegment !== '' && isset($mapaSegmentos[$refererSegment])) {
                    return $mapaSegmentos[$refererSegment];
                }
            }
        }

        if ($idUsuario) {
            $permiso = UserPermisos::where('id_user', $idUsuario)->first();
            if ($permiso && !empty($permiso->clave_departamento)) {
                return $permiso->clave_departamento;
            }
        }

        return MovimientoAuditoria::DEPTO_SISTEMAS;
    }

    /**
     * Sanitiza arrays de datos para asegurar serialización JSON limpia y segura.
     *
     * @param array|null $datos
     * @param int $nivel
     * @return array|null
     */
    public function sanitizarPayload(?array $datos, int $nivel = 0): ?array
    {
        if ($datos === null) {
            return null;
        }

        if ($nivel > 5) {
            return ['_alerta' => '[LIMITE_PROFUNDIDAD_ALCANZADO]'];
        }

        $clavesSensibles = [
            'password', 'contrasena', 'contrasenia', 'token', 'remembertoken',
            'apitoken', 'secret', 'tarjeta', 'creditcard', 'cvv', 'pin',
            'cvv2', 'authtoken', 'accesstoken', 'twofactorsecret', 'twofactorrecoverycodes'
        ];

        $sanitizado = [];
        foreach ($datos as $clave => $valor) {
            $claveNormalizada = strtolower(str_replace(['_', '-'], '', (string) $clave));

            if (in_array($claveNormalizada, $clavesSensibles, true)) {
                $sanitizado[$clave] = '[REDACTED]';
                continue;
            }

            if (is_null($valor) || is_scalar($valor)) {
                if (is_string($valor)) {
                    $sanitizado[$clave] = mb_convert_encoding(substr($valor, 0, 10000), 'UTF-8', 'UTF-8');
                } else {
                    $sanitizado[$clave] = $valor;
                }
            } elseif ($valor instanceof UploadedFile) {
                $sanitizado[$clave] = [
                    '_tipo'            => 'archivo_subido',
                    'nombre_original' => $valor->getClientOriginalName(),
                    'mime_type'       => $valor->getMimeType(),
                    'tamano_bytes'    => $valor->getSize(),
                ];
            } elseif ($valor instanceof Model) {
                $sanitizado[$clave] = $this->sanitizarPayload($valor->attributesToArray(), $nivel + 1);
            } elseif ($valor instanceof Collection) {
                $sanitizado[$clave] = $this->sanitizarPayload($valor->toArray(), $nivel + 1);
            } elseif ($valor instanceof DateTimeInterface) {
                $sanitizado[$clave] = $valor->format('Y-m-d H:i:s');
            } elseif (is_array($valor)) {
                $sanitizado[$clave] = $this->sanitizarPayload($valor, $nivel + 1);
            } elseif (is_resource($valor)) {
                $sanitizado[$clave] = '[RECURSO: ' . get_resource_type($valor) . ']';
            } else {
                $sanitizado[$clave] = '[OBJETO: ' . get_class($valor) . ']';
            }
        }

        return $sanitizado;
    }

    /**
     * Consultas de conveniencia sobre la bitácora
     */
    public function obtenerHistorialSocio(int $idSocio, int $limit = 50): Collection
    {
        return MovimientoAuditoria::porSocio($idSocio)->recientes($limit)->get();
    }

    public function obtenerMovimientosPorTipo(string|array $tipo, int $limit = 50): Collection
    {
        return MovimientoAuditoria::porTipo($tipo)->recientes($limit)->get();
    }

    public function obtenerMovimientosPorRangoFechas(string|Carbon $desde, string|Carbon|null $hasta = null, int $limit = 50): Collection
    {
        return MovimientoAuditoria::porRangoFechas($desde, $hasta)->recientes($limit)->get();
    }

    public function obtenerMovimientosRecientes(int $limit = 50): Collection
    {
        return MovimientoAuditoria::recientes($limit)->get();
    }
}
