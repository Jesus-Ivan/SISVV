<?php

namespace Tests\Feature\E2E;

use App\Http\Controllers\CargosController;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TareasProgramadasTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioSistemas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioSistemas = User::factory()->create([
            'name' => 'Admin Scheduler',
            'email' => 'scheduler.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->usuarioSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->actingAs($this->usuarioSistemas);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Socio',
            'apellido_p' => 'Scheduler',
            'apellido_m' => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // TIER 1: FEATURE COVERAGE (HAPPY PATH - TAREAS PROGRAMADAS R3)
    // =========================================================================

    /**
     * F8: Verifica que la tabla tareas_programadas existe con la estructura requerida.
     */
    public function test_tabla_tareas_programadas_existe_con_estructura_esperada(): void
    {
        if (!Schema::hasTable('tareas_programadas')) {
            $this->markTestIncomplete('La tabla tareas_programadas está pendiente de implementación en Milestone M3.');
        }

        $expectedColumns = [
            'id',
            'tipo_tarea',
            'momento_ejecucion',
            'fecha_programada',
            'payload',
            'estado',
            'intentos',
            'resultado',
            'id_usuario_creador',
            'created_at',
            'updated_at',
        ];

        foreach ($expectedColumns as $col) {
            $this->assertTrue(
                Schema::hasColumn('tareas_programadas', $col),
                "La tabla tareas_programadas debe contener la columna {$col}."
            );
        }
    }

    /**
     * F8: El modelo TareaProgramada castea el payload JSON correctamente.
     */
    public function test_modelo_tarea_programada_persiste_y_castea_payload_json(): void
    {
        if (!class_exists(\App\Models\TareaProgramada::class)) {
            $this->markTestIncomplete('El modelo App\Models\TareaProgramada está pendiente de implementación en Milestone M3.');
        }

        $payload = [
            'id_socio' => 10,
            'accion' => 'BAJA_TEMPORAL',
            'motivo' => 'Fin de temporada invernal',
        ];

        /** @var \App\Models\TareaProgramada $tarea */
        $tarea = \App\Models\TareaProgramada::create([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now()->addDays(5),
            'payload' => $payload,
            'estado' => 'PENDIENTE',
            'id_usuario_creador' => $this->usuarioSistemas->id,
        ]);

        $this->assertNotNull($tarea->id);
        $reloaded = \App\Models\TareaProgramada::find($tarea->id);
        $this->assertIsArray($reloaded->payload);
        $this->assertEquals('BAJA_TEMPORAL', $reloaded->payload['accion']);
    }

    /**
     * F8 & F9: Programación de tarea fuera de ciclo (habilitar/deshabilitar firma).
     */
    public function test_programar_tarea_fuera_de_ciclo_habilitar_firma(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService está pendiente de implementación en Milestone M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Enrique', 'apellido_p' => 'Alfaro', 'firma' => 0]);

        $service = app(\App\Services\TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => [
                'id_socio' => $socio->id,
                'habilitar' => true,
            ],
        ], $this->usuarioSistemas->id);

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tarea->id,
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'estado' => 'PENDIENTE',
        ]);
    }

    /**
     * F9: Ejecución sincrónica de tarea programada vía Job o Service actualiza el estado a EJECUTADA.
     */
    public function test_ejecutar_tarea_job_procesa_tarea_y_actualiza_estado_a_ejecutada(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService está pendiente de implementación en Milestone M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Silvia', 'apellido_p' => 'Pinal', 'firma' => 0]);

        $service = app(\App\Services\TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => [
                'id_socio' => $socio->id,
                'habilitar' => true,
            ],
        ], $this->usuarioSistemas->id);

        if (class_exists(\App\Jobs\EjecutarTareaProgramadaJob::class)) {
            \App\Jobs\EjecutarTareaProgramadaJob::dispatchSync($tarea);
        } else {
            $service->ejecutarTarea($tarea);
        }

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tarea->id,
            'estado' => 'EJECUTADA',
        ]);

        $this->assertEquals(1, $socio->fresh()->firma);
    }

    /**
     * F9: Scheduler fuera de ciclo procesa tareas vencidas e ignora tareas programadas a futuro.
     */
    public function test_procesar_tareas_fuera_de_ciclo_ignora_tareas_futuras(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService está pendiente de implementación en Milestone M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Joaquin', 'apellido_p' => 'Cosio', 'firma' => 0]);

        $service = app(\App\Services\TareaProgramadaService::class);

        $tareaFutura = $service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->addDay(),
            'payload' => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->usuarioSistemas->id);

        $service->procesarTareasPendientesFueraDeCiclo();

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tareaFutura->id,
            'estado' => 'PENDIENTE',
        ]);
        $this->assertEquals(0, $socio->fresh()->firma);
    }

    /**
     * F10: Hook de ejecución pre-facturación se ejecuta sincrónicamente antes de la lectura de socios en CargosController.
     */
    public function test_hook_pre_facturacion_se_ejecuta_antes_de_generar_cargos_mensuales(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService está pendiente de implementación en Milestone M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Diego', 'apellido_p' => 'Luna']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Mensual IND'], ['monto' => 1200.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        $service = app(\App\Services\TareaProgramadaService::class);

        $tarea = $service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTareasPreFacturacion(now()->format('Y-m'));

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tarea->id,
            'estado' => 'EJECUTADA',
        ]);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'estado' => 'CAN',
        ]);
    }

    /**
     * R3 & R1: Toda ejecución automática de tareas programadas genera auditoría con origen PROGRAMADO.
     */
    public function test_tareas_programadas_generan_auditoria_con_origen_programado(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService está pendiente de implementación en Milestone M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Salma', 'apellido_p' => 'Hayek', 'firma' => 0]);

        $service = app(\App\Services\TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => [
                'id_socio' => $socio->id,
                'habilitar' => true,
            ],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tarea);

        if (Schema::hasTable('movimientos_auditoria')) {
            $this->assertDatabaseHas('movimientos_auditoria', [
                'entidad_tipo' => 'Socio',
                'entidad_id' => $socio->id,
                'origen' => 'PROGRAMADO',
                'departamento' => 'SISTEMAS',
            ]);
        }
    }

    // =========================================================================
    // TIER 2: BOUNDARY & CORNER CASES
    // =========================================================================

    /**
     * Corner Case: Payload inválido marca la tarea como FALLIDA sin romper la ejecución de otras tareas.
     */
    public function test_tarea_programada_con_payload_invalido_registra_estado_fallida_sin_romper_cola(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService pendiente de implementación en M3.');
        }

        $service = app(\App\Services\TareaProgramadaService::class);

        $tareaInvalida = $service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => ['id_socio' => 999999999],
        ], $this->usuarioSistemas->id);

        try {
            $service->ejecutarTarea($tareaInvalida);
        } catch (\Throwable $e) {
            // Permitido
        }

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tareaInvalida->id,
            'estado' => 'FALLIDA',
        ]);
    }

    /**
     * Corner Case: Idempotencia - una tarea ya ejecutada no puede ser re-ejecutada.
     */
    public function test_tarea_programada_no_se_ejecuta_dos_veces_idempotencia(): void
    {
        if (!class_exists(\App\Models\TareaProgramada::class)) {
            $this->markTestIncomplete('TareaProgramada pendiente de implementación en M3.');
        }

        $tarea = \App\Models\TareaProgramada::create([
            'tipo_tarea' => 'ACTUALIZAR_CUOTA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subHour(),
            'payload' => ['cuota_id' => 1, 'nuevo_monto' => 500.00],
            'estado' => 'EJECUTADA',
            'id_usuario_creador' => $this->usuarioSistemas->id,
        ]);

        $service = app(\App\Services\TareaProgramadaService::class);

        try {
            $service->ejecutarTarea($tarea);
        } catch (\Throwable $e) {
            // Permitido
        }

        $this->assertEquals('EJECUTADA', $tarea->fresh()->estado);
    }

    /**
     * Corner Case: Cancelar tarea programada cambia su estado a CANCELADA.
     */
    public function test_cancelar_tarea_programada_pendiente_marca_estado_cancelada(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService pendiente de implementación en M3.');
        }

        $service = app(\App\Services\TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->addWeek(),
            'payload' => ['id_socio' => 1, 'habilitar' => false],
        ], $this->usuarioSistemas->id);

        $service->cancelarTarea($tarea, 'Cancelada por el administrador');

        $this->assertDatabaseHas('tareas_programadas', [
            'id' => $tarea->id,
            'estado' => 'CANCELADA',
        ]);
    }

    // =========================================================================
    // TIER 3: CROSS-FEATURE INTERACTIONS
    // =========================================================================

    /**
     * Cross-Feature: Baja temporal pre-facturación evita que el socio reciba cargos en la facturación mensual.
     */
    public function test_pre_facturacion_aplica_baja_temporal_y_socio_no_recibe_cargos_en_facturacion_mensual(): void
    {
        if (!class_exists(\App\Services\TareaProgramadaService::class)) {
            $this->markTestIncomplete('TareaProgramadaService pendiente de implementación en M3.');
        }

        $socio = $this->createSocio(['nombre' => 'Marina', 'apellido_p' => 'De Tavira']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Membresia IND'], ['monto' => 1500.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        $service = app(\App\Services\TareaProgramadaService::class);

        $service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTareasPreFacturacion(now()->format('Y-m'));

        $this->assertEquals('CAN', $socio->fresh()->socioMembresia->estado);

        $controller = app(CargosController::class);
        $controller->cargarMensualidades(new Request(['fecha' => now()->toDateString()]));

        $cargosGenerados = EstadoCuenta::where('id_socio', $socio->id)
            ->whereMonth('fecha', now()->month)
            ->whereYear('fecha', now()->year)
            ->count();

        $this->assertEquals(0, $cargosGenerados);
    }

    /**
     * Tareas pre-facturación programadas para diferentes ciclos futuros (ej. Dic 2026 y Feb 2027)
     * se ejecutan únicamente cuando se procesa su ciclo correspondiente.
     */
    public function test_tareas_pre_facturacion_programadas_para_ciclos_distintos_se_ejecutan_en_su_respectivo_ciclo(): void
    {
        $socio = $this->createSocio(['nombre' => 'Rodrigo', 'apellido_p' => 'Prieto']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $service = app(\App\Services\TareaProgramadaService::class);

        // 1. Tarea para Dic 2026: Asignación de membresía extra
        $tareaDic = $service->programarTarea([
            'tipo_tarea' => \App\Models\TareaProgramada::TIPO_ASIGNACION_MEMBRESIA,
            'momento_ejecucion' => \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => \Carbon\Carbon::parse('2026-12-01'),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_membresia' => 'EVE',
            ],
        ], $this->usuarioSistemas->id);

        // 2. Tarea para Feb 2027: Baja temporal
        $tareaFeb = $service->programarTarea([
            'tipo_tarea' => \App\Models\TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => \Carbon\Carbon::parse('2027-02-01'),
            'payload' => [
                'id_socio' => $socio->id,
            ],
        ], $this->usuarioSistemas->id);

        // Ejecutar corte de facturación Dic 2026
        $ejecutadasDic = $service->ejecutarTareasPreFacturacion('2026-12');
        $this->assertGreaterThanOrEqual(1, $ejecutadasDic);
        $this->assertEquals(\App\Models\TareaProgramada::ESTADO_EJECUTADA, $tareaDic->fresh()->estado);
        $this->assertEquals(\App\Models\TareaProgramada::ESTADO_PENDIENTE, $tareaFeb->fresh()->estado);

        // Ejecutar corte de facturación Ene 2027 (la de Feb debe seguir pendiente)
        $ejecutadasEne = $service->ejecutarTareasPreFacturacion('2027-01');
        $this->assertEquals(0, $ejecutadasEne);
        $this->assertEquals(\App\Models\TareaProgramada::ESTADO_PENDIENTE, $tareaFeb->fresh()->estado);

        // Ejecutar corte de facturación Feb 2027 (ahora sí debe ejecutarse la de Feb)
        $ejecutadasFeb = $service->ejecutarTareasPreFacturacion('2027-02');
        $this->assertEquals(1, $ejecutadasFeb);
        $this->assertEquals(\App\Models\TareaProgramada::ESTADO_EJECUTADA, $tareaFeb->fresh()->estado);
    }
}
