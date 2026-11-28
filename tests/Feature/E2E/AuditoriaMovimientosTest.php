<?php

namespace Tests\Feature\E2E;

use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\IntegrantesSocio;
use App\Models\MovimientoAuditoria;
use App\Models\Recibo;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AuditoriaMovimientosTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSistemas = User::factory()->create([
            'name' => 'Auditor Sistemas',
            'email' => 'auditor.sistemas.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Socio',
            'apellido_p' => 'Auditoria',
            'apellido_m' => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // TIER 1: FEATURE COVERAGE (HAPPY PATH - AUDITORÍA R1, F1, F2)
    // =========================================================================

    /**
     * F1: Verifica que la tabla movimientos_auditoria existe con todas sus columnas especificadas en PROJECT.md.
     */
    public function test_tabla_movimientos_auditoria_existe_con_estructura_esperada(): void
    {
        $this->assertTrue(
            Schema::hasTable('movimientos_auditoria'),
            'La tabla movimientos_auditoria debe existir en la base de datos (Milestone M1).'
        );

        $expectedColumns = [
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

        foreach ($expectedColumns as $column) {
            $this->assertTrue(
                Schema::hasColumn('movimientos_auditoria', $column),
                "La tabla movimientos_auditoria debe contener la columna {$column}."
            );
        }
    }

    /**
     * F1: Verifica que el modelo MovimientoAuditoria existe y castea los campos JSON correctamente.
     */
    public function test_modelo_movimiento_auditoria_persiste_y_castea_snapshots_json(): void
    {
        if (!class_exists(MovimientoAuditoria::class)) {
            $this->markTestIncomplete('El modelo App\Models\MovimientoAuditoria está pendiente de implementación en Milestone M1.');
        }

        $socio = $this->createSocio();
        $datosAnteriores = ['estado' => 'ACTIVO', 'saldo' => 1500.50];
        $datosNuevos = ['estado' => 'CAN', 'saldo' => 0.00];

        /** @var MovimientoAuditoria $auditoria */
        $auditoria = MovimientoAuditoria::create([
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            'entidad_tipo' => 'Socio',
            'entidad_id' => $socio->id,
            'id_socio' => $socio->id,
            'socio_nombre' => $socio->nombre . ' ' . $socio->apellido_p,
            'id_usuario' => $this->userSistemas->id,
            'usuario_nombre' => $this->userSistemas->name,
            'departamento' => 'SIS',
            'origen' => 'MANUAL',
            'datos_anteriores' => $datosAnteriores,
            'datos_nuevos' => $datosNuevos,
            'descripcion' => 'Baja temporal por solicitud de socio',
        ]);

        $this->assertNotNull($auditoria->id);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id' => $auditoria->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            'origen' => 'MANUAL',
        ]);

        $reloaded = MovimientoAuditoria::find($auditoria->id);
        $this->assertIsArray($reloaded->datos_anteriores);
        $this->assertEquals('ACTIVO', $reloaded->datos_anteriores['estado']);
        $this->assertEquals('CAN', $reloaded->datos_nuevos['estado']);
    }

    /**
     * F2: AuditoriaService::registrarMovimiento() persiste eventos manuales con metadatos exactos.
     */
    public function test_auditoria_service_registra_movimiento_manual_exitosamente(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('App\Services\AuditoriaService está pendiente de implementación en Milestone M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Juan', 'apellido_p' => 'Perez']);
        $service = app(\App\Services\AuditoriaService::class);

        $movimiento = $service->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: 'Juan Perez',
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['firma' => 0],
            datosNuevos: ['firma' => 1],
            descripcion: 'Habilitación de firma autorizada por Sistemas'
        );

        $this->assertInstanceOf(MovimientoAuditoria::class, $movimiento);
        $this->assertEquals(MovimientoAuditoria::TIPO_ACTIVACION_FIRMA, $movimiento->tipo_movimiento);
        $this->assertEquals('MANUAL', $movimiento->origen);
        $this->assertEquals('SIS', $movimiento->departamento);
        $this->assertEquals($socio->id, $movimiento->id_socio);
    }

    /**
     * F2: AuditoriaService::registrarMovimiento() soporta eventos automáticos/programados sin usuario interactivo.
     */
    public function test_auditoria_service_registra_movimiento_programado_sin_usuario(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('App\Services\AuditoriaService está pendiente de implementación en Milestone M1.');
        }

        $service = app(\App\Services\AuditoriaService::class);

        $movimiento = $service->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTUALIZACION_MONTO_CUOTA,
            entidadTipo: 'Cuota',
            entidadId: 5,
            idSocio: null,
            socioNombre: null,
            idUsuario: null,
            usuarioNombre: 'SISTEMA_CRON',
            departamento: 'SISTEMAS',
            origen: 'PROGRAMADO',
            datosAnteriores: ['monto' => 200.00],
            datosNuevos: ['monto' => 250.00],
            descripcion: 'Ajuste inflacionario programado fuera de ciclo'
        );

        $this->assertNotNull($movimiento->id);
        $this->assertNull($movimiento->id_usuario);
        $this->assertEquals('PROGRAMADO', $movimiento->origen);
        $this->assertEquals('SISTEMA_CRON', $movimiento->usuario_nombre);
    }

    /**
     * R1 - Operación 1a: Auditoría de cambio de membresía a baja temporal (estado = 'CAN').
     */
    public function test_auditoria_cambio_membresia_baja_temporal(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Carlos', 'apellido_p' => 'Mendoza']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $this->actingAs($this->userSistemas);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre . ' ' . $socio->apellido_p,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['estado' => 'MEN'],
            datosNuevos: ['estado' => 'CAN'],
            descripcion: 'Baja temporal solicitada por socio'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            'entidad_tipo' => 'Socio',
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * R1 - Operación 1b: Auditoría de baja definitiva (soft delete del socio).
     */
    public function test_auditoria_baja_definitiva_socio(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Roberto', 'apellido_p' => 'Garza']);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre . ' ' . $socio->apellido_p,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['deleted_at' => null],
            datosNuevos: ['deleted_at' => now()->toDateTimeString()],
            descripcion: 'Baja definitiva por adeudo acumulado'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            'entidad_tipo' => 'Socio',
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * R1 - Operación 1c: Auditoría de reactivación de socio o membresía.
     */
    public function test_auditoria_reactivacion_socio(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Elena', 'apellido_p' => 'Torres']);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre . ' ' . $socio->apellido_p,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['estado' => 'CAN'],
            datosNuevos: ['estado' => 'MEN'],
            descripcion: 'Reactivación de membresía tras liquidación'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * R1 - Operación 2: Auditoría de registro y eliminación de integrantes.
     */
    public function test_auditoria_registro_y_eliminacion_integrante(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Familia', 'apellido_p' => 'Sanchez']);

        $integrante = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Mateo',
            'apellido_p_integrante' => 'Sanchez',
            'parentesco' => 'Hijo',
        ]);

        $auditoriaService = app(\App\Services\AuditoriaService::class);

        // Registro
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE,
            entidadTipo: 'IntegrantesSocio',
            entidadId: $integrante->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: null,
            datosNuevos: ['nombre' => 'Mateo Sanchez', 'parentesco' => 'Hijo'],
            descripcion: 'Alta de nuevo integrante familiar'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE,
            'entidad_id' => $integrante->id,
            'id_socio' => $socio->id,
        ]);

        // Eliminación suave
        $integrante->delete();

        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            entidadTipo: 'IntegrantesSocio',
            entidadId: $integrante->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['nombre' => 'Mateo Sanchez'],
            datosNuevos: ['deleted_at' => now()->toDateTimeString()],
            descripcion: 'Baja de integrante por mayoría de edad'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            'entidad_id' => $integrante->id,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * R1 - Operación 3: Auditoría de asignación y cambio de cuota fija.
     */
    public function test_auditoria_cambio_cuota_fija_y_personalizada(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Marina', 'apellido_p' => 'Vega']);

        $cuota = Cuota::firstOrCreate(
            ['descripcion' => 'Cuota Test Locker'],
            ['monto' => 300.00, 'tipo' => 'FIJA']
        );

        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'monto_personalizado' => 250.00,
            'texto_concepto' => 'Locker Dama 14',
            'posicion_texto' => 'derecha',
        ]);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            entidadTipo: 'SocioCuota',
            entidadId: $socioCuota->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['monto_personalizado' => 300.00],
            datosNuevos: ['monto_personalizado' => 250.00, 'texto_concepto' => 'Locker Dama 14'],
            descripcion: 'Asignación de cuota personalizada de locker con descuento'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            'entidad_id' => $socioCuota->id,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * R1 - Operación 4: Auditoría de activación y desactivación de firmas.
     */
    public function test_auditoria_activacion_y_desactivacion_firma(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Fernando', 'apellido_p' => 'Colunga', 'firma' => 0]);

        $auditoriaService = app(\App\Services\AuditoriaService::class);

        // Activación
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['firma' => 0],
            datosNuevos: ['firma' => 1],
            descripcion: 'Habilitación de firma desde Sistemas'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            'id_socio' => $socio->id,
        ]);

        // Desactivación
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['firma' => 1],
            datosNuevos: ['firma' => 0],
            descripcion: 'Deshabilitación preventiva de firma'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * R1 - Operación 5: Auditoría de cancelación de recibos.
     */
    public function test_auditoria_cancelacion_recibo(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Patricia', 'apellido_p' => 'Ramos']);

        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => $socio->nombre . ' ' . $socio->apellido_p,
            'total' => 1250.00,
            'corte_caja' => 0,
            'observaciones' => 'Pago mensualidad',
        ]);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CANCELACION_RECIBO,
            entidadTipo: 'Recibo',
            entidadId: $recibo->folio,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: ['folio' => $recibo->folio, 'total' => 1250.00, 'estado' => 'EMITIDO'],
            datosNuevos: ['estado' => 'CANCELADO', 'saldo_revertido' => 1250.00],
            descripcion: 'Cancelación de recibo por duplicidad de pago'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CANCELACION_RECIBO,
            'entidad_id' => $recibo->folio,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * R1 - Operación 6: Auditoría de eliminación de cargos de estado de cuenta.
     */
    public function test_auditoria_eliminacion_cargo_estado_cuenta(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Guillermo', 'apellido_p' => 'Del Toro']);

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cargo indebido de restaurante',
            'cargo' => 450.00,
            'abono' => 0.00,
            'saldo' => 450.00,
        ]);

        $auditoriaService = app(\App\Services\AuditoriaService::class);
        $auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA,
            entidadTipo: 'EstadoCuenta',
            entidadId: $cargo->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: [
                'id' => $cargo->id,
                'concepto' => $cargo->concepto,
                'cargo' => 450.00,
                'saldo' => 450.00,
            ],
            datosNuevos: null,
            descripcion: 'Condonación de cargo indebido autorizado por administración'
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA,
            'entidad_id' => $cargo->id,
            'id_socio' => $socio->id,
        ]);
    }

    // =========================================================================
    // TIER 2: BOUNDARY & CORNER CASES
    // =========================================================================

    /**
     * Boundary: tipo_movimiento vacío lanza excepción de validación o argumento inválido.
     */
    public function test_auditoria_falla_si_tipo_movimiento_es_vacio(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $this->expectException(\Throwable::class);

        $service = app(\App\Services\AuditoriaService::class);
        $service->registrarMovimiento(
            tipoMovimiento: '',
            entidadTipo: 'Socio',
            entidadId: 1,
            idSocio: 1,
            socioNombre: 'Test',
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL'
        );
    }

    /**
     * Boundary: origen inválido (distinto de MANUAL o PROGRAMADO) lanza excepción.
     */
    public function test_auditoria_falla_si_origen_es_invalido(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $this->expectException(\Throwable::class);

        $service = app(\App\Services\AuditoriaService::class);
        $service->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            entidadTipo: 'Socio',
            entidadId: 1,
            idSocio: 1,
            socioNombre: 'Test',
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'INVALID_ORIGIN'
        );
    }

    /**
     * Integrity: Soporte riguroso de caracteres especiales, emojis y acentos en descripcion.
     */
    public function test_auditoria_soporta_caracteres_especiales_y_acentos_en_descripcion(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $service = app(\App\Services\AuditoriaService::class);
        $textoComplejo = "Aclaración técnica: 'Socio canceló' & reingresó con código #1234 — ¿Condonación? ¡Sí, 100%! 🚀 Ñandú";

        $mov = $service->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: 999,
            idSocio: null,
            socioNombre: null,
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            descripcion: $textoComplejo
        );

        $this->assertDatabaseHas('movimientos_auditoria', [
            'id' => $mov->id,
            'descripcion' => $textoComplejo,
        ]);
    }

    /**
     * Integrity: Soporte de payload JSON anidado, matrices y valores nulos sin corrupción de datos.
     */
    public function test_auditoria_soporta_payload_json_anidado_y_masivo(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $socio = $this->createSocio(['nombre' => 'Ana']);
        $service = app(\App\Services\AuditoriaService::class);

        $nestedData = [
            'socio' => ['id' => $socio->id, 'nombre' => 'Ana'],
            'membresias' => [
                ['clave' => 'IND', 'estado' => 'CAN', 'cuota' => 1500.00],
                ['clave' => 'TENIS', 'estado' => 'MEN', 'cuota' => 800.00],
            ],
            'metadata' => [
                'ip' => '127.0.0.1',
                'user_agent' => 'Mozilla/5.0 PHPUnit',
                'flags' => [true, false, null],
            ],
        ];

        $mov = $service->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: 'Ana',
            idUsuario: $this->userSistemas->id,
            usuarioNombre: $this->userSistemas->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: $nestedData,
            datosNuevos: null
        );

        $recovered = MovimientoAuditoria::find($mov->id);
        $this->assertEquals($nestedData, $recovered->datos_anteriores);
        $this->assertNull($recovered->datos_nuevos);
    }

    // =========================================================================
    // TIER 3: CROSS-FEATURE INTERACTIONS
    // =========================================================================

    /**
     * Cross-Feature: Si una transacción de base de datos falla, la auditoría dentro de ella se revierte (Atomicidad).
     */
    public function test_auditoria_dentro_de_transaccion_se_revierte_si_falla_operacion_principal(): void
    {
        if (!class_exists(\App\Services\AuditoriaService::class)) {
            $this->markTestIncomplete('AuditoriaService pendiente de implementación en M1.');
        }

        $service = app(\App\Services\AuditoriaService::class);
        $uniqueToken = 'TOKEN_TEST_ROLLBACK_' . uniqid();

        try {
            DB::transaction(function () use ($service, $uniqueToken) {
                $service->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
                    entidadTipo: 'Socio',
                    entidadId: 777,
                    idSocio: 777,
                    socioNombre: 'Test Rollback',
                    idUsuario: $this->userSistemas->id,
                    usuarioNombre: $this->userSistemas->name,
                    departamento: 'SIS',
                    origen: 'MANUAL',
                    descripcion: $uniqueToken
                );

                throw new \RuntimeException('Fallo intencional para verificar rollback de transacción');
            });
        } catch (\RuntimeException $e) {
            // Excepción esperada
        }

        $this->assertDatabaseMissing('movimientos_auditoria', [
            'descripcion' => $uniqueToken,
        ]);
    }
}
