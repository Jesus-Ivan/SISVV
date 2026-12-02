<?php

namespace Tests\Feature\Auditoria;

use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\User;
use App\Services\AuditoriaService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AuditoriaServiceTest extends TestCase
{
    use DatabaseTransactions;

    private AuditoriaService $auditoriaService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auditoriaService = app(AuditoriaService::class);
    }

    /**
     * Auxiliar para crear un socio de prueba con clave válida.
     */
    private function crearSocioPrueba(string $nombre = 'Juan', string $apellidoP = 'Perez', string $apellidoM = 'Garcia'): Socio
    {
        return Socio::create([
            'nombre'         => $nombre,
            'apellido_p'     => $apellidoP,
            'apellido_m'     => $apellidoM,
            'fecha_registro' => '2026-01-01',
        ]);
    }

    /**
     * Auxiliar para crear un usuario de prueba.
     */
    private function crearUsuarioPrueba(string $name = 'Operador Test'): User
    {
        return User::create([
            'name'     => $name,
            'email'    => 'test_' . uniqid() . '@example.com',
            'password' => bcrypt('secret123'),
        ]);
    }

    public function test_registrar_movimiento_con_argumentos_explicitos(): void
    {
        $socio = $this->crearSocioPrueba('Carlos', 'Santana', 'Lopez');
        $user  = $this->crearUsuarioPrueba('Admin Auditoria');

        $movimiento = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: 'Carlos Santana Lopez',
            idUsuario: $user->id,
            usuarioNombre: $user->name,
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            origen: MovimientoAuditoria::ORIGEN_MANUAL,
            datosAnteriores: ['firma' => 0],
            datosNuevos: ['firma' => 1],
            descripcion: 'Activación manual de firma desde panel sistemas'
        );

        $this->assertInstanceOf(MovimientoAuditoria::class, $movimiento);
        $this->assertEquals(MovimientoAuditoria::TIPO_ACTIVACION_FIRMA, $movimiento->tipo_movimiento);
        $this->assertEquals('Socio', $movimiento->entidad_tipo);
        $this->assertEquals((string) $socio->id, $movimiento->entidad_id);
        $this->assertEquals($socio->id, $movimiento->id_socio);
        $this->assertEquals('Carlos Santana Lopez', $movimiento->socio_nombre);
        $this->assertEquals($user->id, $movimiento->id_usuario);
        $this->assertEquals($user->name, $movimiento->usuario_nombre);
        $this->assertEquals('SIS', $movimiento->departamento);
        $this->assertEquals('MANUAL', $movimiento->origen);
        $this->assertEquals(['firma' => 0], $movimiento->datos_anteriores);
        $this->assertEquals(['firma' => 1], $movimiento->datos_nuevos);
        $this->assertEquals('Activación manual de firma desde panel sistemas', $movimiento->descripcion);

        $this->assertTrue($movimiento->esManual());
        $this->assertFalse($movimiento->esProgramado());

        // Verificar persistencia en base de datos
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id'              => $movimiento->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            'entidad_id'      => (string) $socio->id,
            'id_socio'        => $socio->id,
            'id_usuario'      => $user->id,
        ]);
    }

    public function test_registrar_movimiento_auto_detecta_usuario_autenticado_y_departamento(): void
    {
        $socio = $this->crearSocioPrueba('Ana', 'Gomez', 'Ruiz');
        $user  = $this->crearUsuarioPrueba('Operador Recepcion');
        $this->actingAs($user);

        $movimiento = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: 'SocioMembresia',
            entidadId: 45,
            idSocio: $socio->id
        );

        $this->assertEquals($user->id, $movimiento->id_usuario);
        $this->assertEquals('Operador Recepcion', $movimiento->usuario_nombre);
        $this->assertEquals(MovimientoAuditoria::ORIGEN_MANUAL, $movimiento->origen);
        $this->assertEquals('Ana Gomez Ruiz', $movimiento->socio_nombre);
        $this->assertTrue($movimiento->esManual());
    }

    public function test_registrar_movimiento_auto_detecta_contexto_job_no_autenticado(): void
    {
        $socio = $this->crearSocioPrueba('Pedro', 'Paramo', 'Comala');

        $movimiento = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: 'SocioMembresia',
            entidadId: 99,
            idSocio: $socio->id
        );

        $this->assertNull($movimiento->id_usuario);
        $this->assertEquals('Sistema / Queue Job', $movimiento->usuario_nombre);
        $this->assertEquals(MovimientoAuditoria::DEPTO_JOB_AUTOMATICO, $movimiento->departamento);
        $this->assertEquals(MovimientoAuditoria::ORIGEN_PROGRAMADO, $movimiento->origen);
        $this->assertEquals('Pedro Paramo Comala', $movimiento->socio_nombre);
        $this->assertTrue($movimiento->esProgramado());
    }

    public function test_transaccion_rollback_atomicidad_revierte_auditoria_si_operacion_falla(): void
    {
        $socio = $this->crearSocioPrueba('Maria', 'Felix', 'Alamo');
        $entidadIdUnico = 'TEST-ROLLBACK-' . uniqid();

        try {
            DB::transaction(function () use ($socio, $entidadIdUnico) {
                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
                    entidadTipo: 'SocioCuota',
                    entidadId: $entidadIdUnico,
                    idSocio: $socio->id
                );

                throw new Exception('Fallo deliberado para probar rollback atómico.');
            });
        } catch (Exception $e) {
            $this->assertEquals('Fallo deliberado para probar rollback atómico.', $e->getMessage());
        }

        $this->assertDatabaseMissing('movimientos_auditoria', [
            'entidad_id' => $entidadIdUnico,
        ]);
    }

    public function test_transaccion_commit_persiste_auditoria_cuando_transaccion_externa_tiene_exito(): void
    {
        $socio = $this->crearSocioPrueba('Emiliano', 'Zapata', 'Salazar');
        $entidadIdUnico = 'TEST-COMMIT-' . uniqid();

        DB::transaction(function () use ($socio, $entidadIdUnico) {
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
                entidadTipo: 'Socio',
                entidadId: $entidadIdUnico,
                idSocio: $socio->id
            );
        });

        $this->assertDatabaseHas('movimientos_auditoria', [
            'entidad_id' => $entidadIdUnico,
            'id_socio'   => $socio->id,
        ]);
    }

    public function test_movimiento_auditoria_es_estrictamente_inmutable_al_actualizar(): void
    {
        $socio = $this->crearSocioPrueba('Inmutable', 'Test', 'Mod');

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Los registros de auditoría son inmutables');

        $mov->update(['usuario_nombre' => 'IntentoDeModificacion']);
    }

    public function test_movimiento_auditoria_es_estrictamente_inmutable_al_eliminar(): void
    {
        $socio = $this->crearSocioPrueba('Inmutable', 'Test', 'Del');

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id
        );

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Los registros de auditoría son inmutables');

        $mov->delete();
    }

    public function test_sanitizacion_redacta_claves_sensibles(): void
    {
        $socio = $this->crearSocioPrueba('Seguridad', 'Payload', 'Demo');

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            datosNuevos: [
                'password'       => 'secreto_super_seguro_123',
                'contrasena'     => 'clave123',
                'token'          => 'xyz-jwt-token',
                'api_token'      => 'api-key-999',
                'secret'         => 'app_secret_value',
                'tarjeta'        => '4111111111111111',
                'cvv'            => '123',
                'campo_normal'   => 'valor_legitimo',
            ]
        );

        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['password']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['contrasena']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['token']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['api_token']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['secret']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['tarjeta']);
        $this->assertEquals('[REDACTED]', $mov->datos_nuevos['cvv']);
        $this->assertEquals('valor_legitimo', $mov->datos_nuevos['campo_normal']);
    }

    public function test_sanitizacion_convierte_uploaded_file_a_metadata_segura(): void
    {
        $socio = $this->crearSocioPrueba('Archivo', 'Upload', 'Test');
        $fakeFile = UploadedFile::fake()->image('fotografia.jpg', 640, 480)->size(150);

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE,
            entidadTipo: 'IntegrantesSocio',
            entidadId: 501,
            idSocio: $socio->id,
            datosNuevos: [
                'nombre' => 'Hijo Test',
                'foto'   => $fakeFile,
            ]
        );

        $this->assertIsArray($mov->datos_nuevos['foto']);
        $this->assertEquals('archivo_subido', $mov->datos_nuevos['foto']['_tipo']);
        $this->assertEquals('fotografia.jpg', $mov->datos_nuevos['foto']['nombre_original']);
        $this->assertEquals('image/jpeg', $mov->datos_nuevos['foto']['mime_type']);
        $this->assertArrayHasKey('tamano_bytes', $mov->datos_nuevos['foto']);
    }

    public function test_sanitizacion_convierte_recursos_modelos_y_limita_profundidad(): void
    {
        $socio = $this->crearSocioPrueba('Recursion', 'Stream', 'Test');
        $stream = fopen('php://temp', 'r+');
        fwrite($stream, 'contenido stream temporal');

        $estructuraProfunda = [
            'n1' => [
                'n2' => [
                    'n3' => [
                        'n4' => [
                            'n5' => [
                                'n6' => [
                                    'n7' => 'demasiado profundo',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            entidadTipo: 'SocioCuota',
            entidadId: 88,
            idSocio: $socio->id,
            datosNuevos: [
                'stream_recurso' => $stream,
                'anidado'        => $estructuraProfunda,
            ]
        );

        fclose($stream);

        $this->assertStringStartsWith('[RECURSO:', $mov->datos_nuevos['stream_recurso']);
        $this->assertEquals(
            ['_alerta' => '[LIMITE_PROFUNDIDAD_ALCANZADO]'],
            $mov->datos_nuevos['anidado']['n1']['n2']['n3']['n4']['n5']
        );
    }

    public function test_rechazo_tipo_movimiento_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("El tipo de movimiento 'TIPO_TOTALMENTE_INVALIDO' no es válido.");

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: 'TIPO_TOTALMENTE_INVALIDO',
            entidadTipo: 'Socio',
            entidadId: 1
        );
    }

    public function test_rechazo_origen_invalido(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("El origen 'ORIGEN_INVALIDO' no es válido.");

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: 1,
            origen: 'ORIGEN_INVALIDO'
        );
    }

    public function test_relacion_socio_con_soft_delete(): void
    {
        $socio = $this->crearSocioPrueba('Socio', 'Para', 'Eliminar');
        $socioId = $socio->id;
        $socio->delete(); // Soft delete

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            entidadTipo: 'Socio',
            entidadId: $socioId,
            idSocio: $socioId
        );

        $this->assertNotNull($mov->socio);
        $this->assertEquals($socioId, $mov->socio->id);
        $this->assertTrue($mov->socio->trashed());
    }

    public function test_movimiento_de_catalogo_sin_socio(): void
    {
        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTUALIZACION_CUOTA_CATALOGO,
            entidadTipo: 'Cuota',
            entidadId: 12,
            idSocio: null,
            datosAnteriores: ['monto' => 500.00],
            datosNuevos: ['monto' => 600.00],
            descripcion: 'Aumento anual de cuota de catálogo'
        );

        $this->assertNull($mov->id_socio);
        $this->assertNull($mov->socio_nombre);
        $this->assertNull($mov->socio);
        $this->assertEquals(MovimientoAuditoria::TIPO_ACTUALIZACION_CUOTA_CATALOGO, $mov->tipo_movimiento);
    }

    public function test_scopes_de_consulta_y_metodos_de_conveniencia(): void
    {
        $socio1 = $this->crearSocioPrueba('Scope1', 'A', 'B');
        $socio2 = $this->crearSocioPrueba('Scope2', 'C', 'D');
        $user   = $this->crearUsuarioPrueba('User Scope');

        $mov1 = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio1->id,
            idSocio: $socio1->id,
            idUsuario: $user->id,
            usuarioNombre: $user->name,
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            origen: MovimientoAuditoria::ORIGEN_MANUAL
        );

        $mov2 = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio2->id,
            idSocio: $socio2->id,
            idUsuario: null,
            usuarioNombre: 'Sistema / Queue Job',
            departamento: MovimientoAuditoria::DEPTO_JOB_AUTOMATICO,
            origen: MovimientoAuditoria::ORIGEN_PROGRAMADO
        );

        // Scope porSocio
        $resultadoSocio1 = MovimientoAuditoria::porSocio($socio1->id)->get();
        $this->assertTrue($resultadoSocio1->contains('id', $mov1->id));
        $this->assertFalse($resultadoSocio1->contains('id', $mov2->id));

        // Scope porTipo
        $resultadoTipo = MovimientoAuditoria::porTipo(MovimientoAuditoria::TIPO_ACTIVACION_FIRMA)->get();
        $this->assertTrue($resultadoTipo->contains('id', $mov1->id));
        $this->assertFalse($resultadoTipo->contains('id', $mov2->id));

        // Scope porOrigen
        $resultadoProgramado = MovimientoAuditoria::porOrigen(MovimientoAuditoria::ORIGEN_PROGRAMADO)->get();
        $this->assertTrue($resultadoProgramado->contains('id', $mov2->id));
        $this->assertFalse($resultadoProgramado->contains('id', $mov1->id));

        // Scope porDepartamento
        $resultadoDepto = MovimientoAuditoria::porDepartamento(MovimientoAuditoria::DEPTO_SISTEMAS)->get();
        $this->assertTrue($resultadoDepto->contains('id', $mov1->id));
        $this->assertFalse($resultadoDepto->contains('id', $mov2->id));

        // Scope porUsuario
        $resultadoUsuario = MovimientoAuditoria::porUsuario($user->id)->get();
        $this->assertTrue($resultadoUsuario->contains('id', $mov1->id));
        $this->assertFalse($resultadoUsuario->contains('id', $mov2->id));

        // Métodos de conveniencia de AuditoriaService
        $historialSocio1 = $this->auditoriaService->obtenerHistorialSocio($socio1->id);
        $this->assertTrue($historialSocio1->contains('id', $mov1->id));

        $porTipoServicio = $this->auditoriaService->obtenerMovimientosPorTipo(MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA);
        $this->assertTrue($porTipoServicio->contains('id', $mov2->id));

        $recientes = $this->auditoriaService->obtenerMovimientosRecientes(10);
        $this->assertTrue($recientes->contains('id', $mov1->id));
        $this->assertTrue($recientes->contains('id', $mov2->id));
    }

    public function test_tabla_movimientos_auditoria_estructura_y_columnas(): void
    {
        $this->assertTrue(Schema::hasTable('movimientos_auditoria'));
        $columnasEsperadas = [
            'id',
            'tipo_movimiento',
            'entidad_tipo',
            'entidad_id',
            'id_socio',
            'socio_nombre',
            'id_usuario',
            'usuario_nombre',
            'departamento',
            'origen',
            'datos_anteriores',
            'datos_nuevos',
            'descripcion',
            'created_at',
            'updated_at',
        ];

        $this->assertTrue(Schema::hasColumns('movimientos_auditoria', $columnasEsperadas));
    }

    public function test_modelo_constantes_y_relaciones(): void
    {
        $constantesEsperadas = [
            'TIPO_ALTA_SOCIO',
            'TIPO_BAJA_TEMPORAL_MEMBRESIA',
            'TIPO_BAJA_DEFINITIVA_SOCIO',
            'TIPO_REACTIVACION_SOCIO',
            'TIPO_CAMBIO_TIPO_MEMBRESIA',
            'TIPO_CAMBIO_ESTADO_MEMBRESIA',
            'TIPO_ADQUISICION_MEMBRESIA_EXTRA',
            'TIPO_BAJA_MEMBRESIA',
            'TIPO_EXCEPCION_INTEGRANTES_SOCIO',
            'TIPO_REGISTRO_INTEGRANTE',
            'TIPO_ELIMINACION_INTEGRANTE',
            'TIPO_REACTIVACION_INTEGRANTE',
            'TIPO_ASIGNACION_CUOTA_FIJA',
            'TIPO_CAMBIO_CUOTA_FIJA',
            'TIPO_BAJA_CUOTA_FIJA',
            'TIPO_ACTUALIZACION_CUOTA_CATALOGO',
            'TIPO_ACTIVACION_FIRMA',
            'TIPO_DESACTIVACION_FIRMA',
            'TIPO_CANCELACION_RECIBO',
            'TIPO_ELIMINACION_CARGO_ESTADO_CUENTA',
            'TIPO_ACTIVACION_ANUALIDAD',
            'TIPO_DESACTIVACION_ANUALIDAD',
            'TIPO_ASIGNACION_LOCKER',
            'TIPO_BAJA_LOCKER',
            'TIPO_TRANSFERENCIA_LOCKER',
            'TIPO_MANTENIMIENTO_LOCKER',
            'TIPO_SALIDA_MANTENIMIENTO_LOCKER',
            'TIPO_REMOCION_INTEGRANTE_LOCKER',
        ];

        foreach ($constantesEsperadas as $constante) {
            $this->assertTrue(
                defined(MovimientoAuditoria::class . '::' . $constante),
                "La constante {$constante} no está definida en MovimientoAuditoria."
            );
        }

        $this->assertCount(29, MovimientoAuditoria::TIPOS_VALIDOS);
    }

    public function test_resolver_departamento_actual_por_ruta_http(): void
    {
        $user = $this->crearUsuarioPrueba();
        $this->actingAs($user);

        // Simulamos petición a ruta recepcion
        $this->instance('request', \Illuminate\Http\Request::create('/recepcion/socios', 'GET'));

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: 1
        );

        $this->assertEquals(MovimientoAuditoria::DEPTO_RECEPCION, $mov->departamento);
    }
}
