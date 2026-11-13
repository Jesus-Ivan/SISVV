<?php

namespace Tests\Feature\Auditoria;

use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\User;
use App\Services\AuditoriaService;
use Exception;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AuditoriaEdgeCasesTest extends TestCase
{
    use DatabaseTransactions;

    private AuditoriaService $auditoriaService;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.connections.mysql.database' => 'sisvvdb']);
        DB::purge('mysql');
        DB::reconnect('mysql');
        $this->auditoriaService = app(AuditoriaService::class);
    }

    private function crearSocioPrueba(string $nombre = 'SocioEdge', string $apellidoP = 'Challenger', string $apellidoM = 'M1'): Socio
    {
        return Socio::create([
            'nombre'         => $nombre,
            'apellido_p'     => $apellidoP,
            'apellido_m'     => $apellidoM,
            'fecha_registro' => '2026-01-01',
        ]);
    }

    private function crearUsuarioPrueba(string $name = 'Usuario Edge'): User
    {
        return User::create([
            'name'     => $name,
            'email'    => 'edge_' . uniqid() . '@example.com',
            'password' => bcrypt('password123'),
        ]);
    }

    /**
     * Reto 1: Probar exhaustivamente los 17 tipos válidos de movimiento auditables.
     */
    public function test_todos_los_17_tipos_de_movimiento_se_registran_y_persisten_correctamente(): void
    {
        $socio = $this->crearSocioPrueba('Socio17', 'Tipos', 'Auditoria');
        $user = $this->crearUsuarioPrueba('Operador 17 Tipos');

        $tipos = MovimientoAuditoria::TIPOS_VALIDOS;
        $this->assertCount(18, $tipos, 'Debe haber 17 tipos de movimientos canónicos más alias.');

        foreach ($tipos as $indice => $tipo) {
            $entidadId = "ENT-" . ($indice + 1) . "-" . uniqid();
            $movimiento = $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: $tipo,
                entidadTipo: 'TestEntity',
                entidadId: $entidadId,
                idSocio: $socio->id,
                socioNombre: 'Socio17 Tipos',
                idUsuario: $user->id,
                usuarioNombre: $user->name,
                departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
                origen: ($indice % 2 === 0) ? MovimientoAuditoria::ORIGEN_MANUAL : MovimientoAuditoria::ORIGEN_PROGRAMADO,
                datosAnteriores: ['tipo' => $tipo, 'indice' => $indice],
                datosNuevos: ['tipo' => $tipo, 'indice' => $indice, 'status' => 'OK'],
                descripcion: "Prueba adversarial para tipo de movimiento: {$tipo}"
            );

            $this->assertInstanceOf(MovimientoAuditoria::class, $movimiento);
            $this->assertEquals($tipo, $movimiento->tipo_movimiento);
            $this->assertEquals($entidadId, $movimiento->entidad_id);
            $this->assertEquals($socio->id, $movimiento->id_socio);

            $this->assertDatabaseHas('movimientos_auditoria', [
                'id'              => $movimiento->id,
                'tipo_movimiento' => $tipo,
                'entidad_id'      => $entidadId,
            ]);
        }
    }

    /**
     * Reto 2: Longitudes límite y strings vacíos en campos VARCHAR y TEXT.
     */
    public function test_longitudes_limite_y_strings_vacios(): void
    {
        $socio = $this->crearSocioPrueba('SocioBoundary', 'Perez', 'Lopez');

        // Valores exactos en los límites de columna
        $entidadTipo60 = str_repeat('A', 60);
        $entidadId50   = str_repeat('B', 50);
        $socioNombre255 = str_repeat('C', 255);
        $usuarioNombre255 = str_repeat('D', 255);
        $depto50 = str_repeat('E', 50);
        $desc10k = str_repeat('Texto largo de auditoria. ', 400); // > 10,000 chars

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: $entidadTipo60,
            entidadId: $entidadId50,
            idSocio: $socio->id,
            socioNombre: $socioNombre255,
            usuarioNombre: $usuarioNombre255,
            departamento: $depto50,
            origen: MovimientoAuditoria::ORIGEN_MANUAL,
            descripcion: $desc10k
        );

        $this->assertEquals($entidadTipo60, $mov->entidad_tipo);
        $this->assertEquals($entidadId50, $mov->entidad_id);
        $this->assertEquals($socioNombre255, $mov->socio_nombre);
        $this->assertEquals($usuarioNombre255, $mov->usuario_nombre);
        $this->assertEquals($depto50, $mov->departamento);
        $this->assertEquals($desc10k, $mov->descripcion);

        // Strings vacíos
        $movVacio = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            entidadTipo: 'Socio',
            entidadId: '0',
            idSocio: null,
            socioNombre: '',
            usuarioNombre: '',
            departamento: '',
            origen: MovimientoAuditoria::ORIGEN_MANUAL,
            descripcion: ''
        );

        $this->assertEquals('', $movVacio->socio_nombre);
        $this->assertEquals('', $movVacio->usuario_nombre);
        $this->assertEquals('', $movVacio->departamento);
        $this->assertEquals('', $movVacio->descripcion);
    }

    /**
     * Reto 3: Caracteres Unicode multi-byte (4-bytes UTF-8 emojis, tildes, caracteres asiáticos).
     */
    public function test_unicode_emojis_y_caracteres_multibyte(): void
    {
        $socio = $this->crearSocioPrueba('René', 'Muñoz', 'Ñandú');

        $payloadUnicode = [
            'emoji'       => '🎯 🚀 🔥 💎 ⚡ 🛡️',
            'caracteres'  => 'Áéíóú Üü Ññ ¿¡ —',
            'kanji'       => '監査証跡システム (Sistema de Auditoría)',
            'multilinea'  => "Línea 1\nLínea 2\r\nLínea 3 con tab\tfin",
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            socioNombre: 'René Muñoz Ñandú 🏌️‍♂️',
            usuarioNombre: 'SuperAdministrador 🔐',
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            origen: MovimientoAuditoria::ORIGEN_MANUAL,
            datosAnteriores: $payloadUnicode,
            datosNuevos: array_merge($payloadUnicode, ['estado' => 'ACTIVO ✅']),
            descripcion: 'Activación con caracteres especiales y emojis: 🛡️ Éxito total.'
        );

        $this->assertEquals('René Muñoz Ñandú 🏌️‍♂️', $mov->socio_nombre);
        $this->assertEquals('🎯 🚀 🔥 💎 ⚡ 🛡️', $mov->datos_anteriores['emoji']);
        $this->assertEquals('監査証跡システム (Sistema de Auditoría)', $mov->datos_anteriores['kanji']);
        $this->assertEquals('ACTIVO ✅', $mov->datos_nuevos['estado']);

        // Recargar desde BD fresca para validar encoding en MySQL
        $fresco = MovimientoAuditoria::find($mov->id);
        $this->assertEquals('René Muñoz Ñandú 🏌️‍♂️', $fresco->socio_nombre);
        $this->assertEquals('ACTIVO ✅', $fresco->datos_nuevos['estado']);
    }

    /**
     * Reto 4: Contexto de Queue Job / Consola no autenticado con simulación de headers o parámetros.
     */
    public function test_contexto_job_no_autenticado_sin_usuario_ni_socio(): void
    {
        auth()->logout();
        $this->assertFalse(auth()->check());

        // Caso puramente automatizado sin socio ni usuario
        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTUALIZACION_CUOTA_CATALOGO,
            entidadTipo: 'Cuota',
            entidadId: 'CUOTA-GENERAL-2026',
            idSocio: null,
            socioNombre: null,
            idUsuario: null,
            usuarioNombre: null,
            departamento: null,
            origen: null,
            datosAnteriores: ['monto' => 1500.00],
            datosNuevos: ['monto' => 1800.00],
            descripcion: 'Aumento general de cuotas de catálogo por job de inflación'
        );

        $this->assertNull($mov->id_socio);
        $this->assertNull($mov->socio_nombre);
        $this->assertNull($mov->id_usuario);
        $this->assertEquals('Sistema / Queue Job', $mov->usuario_nombre);
        $this->assertEquals(MovimientoAuditoria::DEPTO_JOB_AUTOMATICO, $mov->departamento);
        $this->assertEquals(MovimientoAuditoria::ORIGEN_PROGRAMADO, $mov->origen);
        $this->assertTrue($mov->esProgramado());
        $this->assertFalse($mov->esManual());
    }

    /**
     * Reto 5: Claves foráneas inexistentes (id_socio e id_usuario no registrados en BD).
     * MySQL debe rechazar con excepción de integridad referencial.
     */
    public function test_rechazo_de_claves_foraneas_inexistentes_preserva_integridad(): void
    {
        // 1. Socio inexistente
        $idSocioInexistente = 99999999;
        $this->assertNull(Socio::find($idSocioInexistente));

        $this->expectException(QueryException::class);

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: 'Socio',
            entidadId: (string) $idSocioInexistente,
            idSocio: $idSocioInexistente,
            socioNombre: 'Socio Fantasma',
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            origen: MovimientoAuditoria::ORIGEN_MANUAL
        );
    }

    /**
     * Reto 5b: Usuario inexistente debe rechazar con violación de clave foránea.
     */
    public function test_rechazo_de_usuario_inexistente_preserva_integridad(): void
    {
        $socio = $this->crearSocioPrueba('Valido', 'Socio', 'Prueba');
        $idUsuarioInexistente = 99999999;
        $this->assertNull(User::find($idUsuarioInexistente));

        $this->expectException(QueryException::class);

        $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            idUsuario: $idUsuarioInexistente,
            usuarioNombre: 'Usuario Fantasma',
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            origen: MovimientoAuditoria::ORIGEN_MANUAL
        );
    }

    /**
     * Reto 6: Truncamiento seguro de cadenas mayores a 10,000 caracteres dentro del payload JSON.
     */
    public function test_payload_truncamiento_de_cadenas_extremas_a_10000_caracteres(): void
    {
        $socio = $this->crearSocioPrueba('Truncate', 'Test', 'Payload');

        $cadenaMasiva = str_repeat('X', 25000); // 25,000 chars

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            datosNuevos: [
                'clave_normal' => 'ok',
                'campo_masivo' => $cadenaMasiva,
            ]
        );

        $campoSanitizado = $mov->datos_nuevos['campo_masivo'];
        $this->assertEquals(10000, strlen($campoSanitizado), 'El string masivo debe truncarse exactamente a 10,000 caracteres');
        $this->assertEquals(str_repeat('X', 10000), $campoSanitizado);
    }

    /**
     * Reto 7: Límite de profundidad recursiva en arrays altamente anidados.
     */
    public function test_payload_profundidad_recursiva_exhaustiva(): void
    {
        $socio = $this->crearSocioPrueba('Anidado', 'Profundo', 'Demo');

        // Construir estructura de 8 niveles de anidamiento
        $arrayProfundo = [
            'nivel1' => [
                'nivel2' => [
                    'nivel3' => [
                        'nivel4' => [
                            'nivel5' => [
                                'nivel6' => [
                                    'nivel7' => 'alcanzado',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            datosNuevos: $arrayProfundo
        );

        $nivel5 = $mov->datos_nuevos['nivel1']['nivel2']['nivel3']['nivel4']['nivel5'];
        $this->assertArrayHasKey('_alerta', $nivel5['nivel6']);
        $this->assertEquals('[LIMITE_PROFUNDIDAD_ALCANZADO]', $nivel5['nivel6']['_alerta']);
    }

    /**
     * Reto 8: Redacción de todas las variaciones de nombres de claves sensibles.
     */
    public function test_redaccion_exhaustiva_de_credenciales_y_tokens(): void
    {
        $socio = $this->crearSocioPrueba('Seguridad', 'Redaction', 'Audit');

        $clavesAdversarias = [
            'password'                   => 'admin123',
            'Password'                   => 'CaseInsensitive',
            'pass_word'                  => 'snake_case',
            'CONTRASENA'                 => 'MAYUSCULAS',
            'contrasenia'                => 'acentuacion_fonetica',
            'token'                      => 'eyJhbGciOi...',
            'remember_token'             => 'rem-tok-123',
            'api_token'                  => 'api-9988',
            'secret'                     => 's3cr3t!',
            'tarjeta'                    => '5500000000000004',
            'credit_card'                => '4111222233334444',
            'cvv'                        => '999',
            'cvv2'                       => '888',
            'pin'                        => '1234',
            'two_factor_secret'          => '2fa-secret-abc',
            'two_factor_recovery_codes'  => ['code1', 'code2'],
            'campo_seguro'               => 'este_valor_no_debe_redactarse',
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            datosNuevos: $clavesAdversarias
        );

        $nuevos = $mov->datos_nuevos;
        $this->assertEquals('[REDACTED]', $nuevos['password']);
        $this->assertEquals('[REDACTED]', $nuevos['Password']);
        $this->assertEquals('[REDACTED]', $nuevos['CONTRASENA']);
        $this->assertEquals('[REDACTED]', $nuevos['contrasenia']);
        $this->assertEquals('[REDACTED]', $nuevos['token']);
        $this->assertEquals('[REDACTED]', $nuevos['remember_token']);
        $this->assertEquals('[REDACTED]', $nuevos['api_token']);
        $this->assertEquals('[REDACTED]', $nuevos['secret']);
        $this->assertEquals('[REDACTED]', $nuevos['tarjeta']);
        $this->assertEquals('[REDACTED]', $nuevos['credit_card']);
        $this->assertEquals('[REDACTED]', $nuevos['cvv']);
        $this->assertEquals('[REDACTED]', $nuevos['cvv2']);
        $this->assertEquals('[REDACTED]', $nuevos['pin']);
        $this->assertEquals('[REDACTED]', $nuevos['two_factor_secret']);
        $this->assertEquals('[REDACTED]', $nuevos['two_factor_recovery_codes']);
        $this->assertEquals('este_valor_no_debe_redactarse', $nuevos['campo_seguro']);
    }

    /**
     * Reto 9: Manejo de objetos complejos, UploadedFile, Modelos Eloquent y Recursos PHP.
     */
    public function test_sanitizacion_de_tipos_complejos_evita_errores_de_serializacion(): void
    {
        $socio = $this->crearSocioPrueba('TiposComplejos', 'Test', 'Serialization');

        $archivo = UploadedFile::fake()->create('documento_contrato.pdf', 1024, 'application/pdf');
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, 'contenido de prueba en memoria');

        $payload = [
            'fecha'      => Carbon::create(2026, 11, 8, 12, 0, 0),
            'archivo'    => $archivo,
            'modelo'     => $socio,
            'coleccion'  => collect(['a' => 1, 'b' => 2]),
            'recurso'    => $stream,
            'objeto_std' => (object) ['foo' => 'bar'],
            'booleano'   => true,
            'flotante'   => 1234.56,
            'negativo'   => -987,
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            datosNuevos: $payload
        );

        fclose($stream);

        $nuevos = $mov->datos_nuevos;
        $this->assertEquals('2026-11-08 12:00:00', $nuevos['fecha']);
        $this->assertEquals('archivo_subido', $nuevos['archivo']['_tipo']);
        $this->assertEquals('documento_contrato.pdf', $nuevos['archivo']['nombre_original']);
        $this->assertEquals('application/pdf', $nuevos['archivo']['mime_type']);
        $this->assertEquals((string) $socio->id, (string) $nuevos['modelo']['id']);
        $this->assertEquals(['a' => 1, 'b' => 2], $nuevos['coleccion']);
        $this->assertStringContainsString('[RECURSO:', $nuevos['recurso']);
        $this->assertStringContainsString('[OBJETO: stdClass]', $nuevos['objeto_std']);
        $this->assertTrue($nuevos['booleano']);
        $this->assertEquals(1234.56, $nuevos['flotante']);
        $this->assertEquals(-987, $nuevos['negativo']);
    }

    /**
     * Reto 10: Auto-resolución del nombre del socio omitido pero con socio soft-deleted.
     */
    public function test_autoresolucion_nombre_socio_incluso_si_esta_en_soft_delete(): void
    {
        $socio = $this->crearSocioPrueba('Ignacio', 'Allende', 'Unzaga');
        $socio->delete(); // Soft delete

        $this->assertTrue($socio->trashed());

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            entidadTipo: 'Socio',
            entidadId: (string) $socio->id,
            idSocio: $socio->id,
            socioNombre: null // Omitido a propósito
        );

        $this->assertEquals('Ignacio Allende Unzaga', $mov->socio_nombre);
        $this->assertNotNull($mov->socio);
        $this->assertEquals($socio->id, $mov->socio->id);
    }
}
