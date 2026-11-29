<?php

namespace Tests\Feature\E2E;

use App\Constants\LockersConstants;
use App\Http\Controllers\CargosController;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\HistorialAsignacionLocker;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\SocioService;
use App\Services\TareaProgramadaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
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
                'departamento' => \App\Models\MovimientoAuditoria::DEPTO_SISTEMAS,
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

    // =========================================================================
    // TIER 4: OBSERVACIONES TAREAS PROGRAMADAS Y AUDITORÍA (PLAN 8 MEJORAS)
    // =========================================================================

    protected function getAvailableLockerNumber(): int
    {
        $numero = 55000;
        while (Locker::where('numero', $numero)->exists() && $numero < 65500) {
            $numero++;
        }

        return $numero;
    }

    /**
     * Obs 1: Todas las tareas programadas propagan 'motivo' hasta movimientos_auditoria.descripcion.
     */
    public function test_observaciones_motivo_se_guardan_en_todas_las_tareas_programadas(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        Membresias::firstOrCreate(['clave' => 'FAM'], ['descripcion' => 'FAMILIAR']);
        Membresias::firstOrCreate(['clave' => 'EVE'], ['descripcion' => 'EVENTUAL']);

        $socio = $this->createSocio(['firma' => 0]);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        $integrante = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Marco',
            'apellido_p_integrante' => 'Polo',
            'parentesco' => 'Hijo',
        ]);
        $integrante->delete();

        $cuotaCatalogo = Cuota::create(['descripcion' => 'Cuota Obs1 Catalogo', 'tipo' => 'FIJA', 'monto' => 300.00]);
        $cuotaAdicional = Cuota::create(['descripcion' => 'Cuota Obs1 Adicional', 'tipo' => 'FIJA', 'monto' => 250.00]);
        $scPersonalizada = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaAdicional->id, 'monto_personalizado' => 200.00]);

        $service = app(TareaProgramadaService::class);

        // 1. Cambio de membresía (IND -> FAM para habilitar cupo de integrantes)
        $tCambioMem = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_CAMBIO_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_anterior' => 'IND',
                'nueva_clave' => 'FAM',
                'motivo' => 'Motivo cambio membresia obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tCambioMem);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
            'id_socio' => $socio->id,
            'descripcion' => 'Motivo cambio membresia obs1',
        ]);

        // 2. Reactivación de integrante (ya con membresía FAM)
        $tInt = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_REACTIVACION_INTEGRANTE,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada' => now(),
            'payload' => ['id_integrante' => $integrante->id, 'motivo' => 'Motivo reactivacion integrante obs1'],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tInt);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_INTEGRANTE,
            'entidad_id' => $integrante->id,
            'descripcion' => 'Motivo reactivacion integrante obs1',
        ]);

        // 3. Asignación membresía adicional
        $tAsigMem = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ASIGNACION_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_membresia' => 'EVE',
                'motivo' => 'Motivo asignacion membresia obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tAsigMem);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ADQUISICION_MEMBRESIA_EXTRA,
            'id_socio' => $socio->id,
            'descripcion' => 'Motivo asignacion membresia obs1',
        ]);

        // 4. Asignación de cuota fija
        $tAsigCuota = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'id_cuota' => $cuotaCatalogo->id,
                'motivo' => 'Motivo asignacion cuota fija obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tAsigCuota);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA,
            'id_socio' => $socio->id,
            'descripcion' => 'Motivo asignacion cuota fija obs1',
        ]);

        // 5. Actualización de cuota en catálogo
        $tActCuota = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada' => now(),
            'payload' => [
                'id_cuota' => $cuotaCatalogo->id,
                'nuevo_monto' => 450.00,
                'motivo' => 'Motivo actualizacion catalogo obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tActCuota);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTUALIZACION_MONTO_CUOTA,
            'entidad_id' => $cuotaCatalogo->id,
            'descripcion' => 'Motivo actualizacion catalogo obs1',
        ]);

        // 6. Actualización de cuota personalizada
        $tActPers = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio_cuota' => $scPersonalizada->id,
                'nuevo_monto' => 180.00,
                'motivo' => 'Motivo actualizacion personalizada obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tActPers);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            'id_socio' => $socio->id,
            'descripcion' => 'Motivo actualizacion personalizada obs1',
        ]);

        // 7. Cambio de estado de firma
        $tFirma = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'habilitar' => true,
                'motivo' => 'Motivo habilitacion firma obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tFirma);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            'id_socio' => $socio->id,
            'descripcion' => 'Motivo habilitacion firma obs1',
        ]);

        // 8. Reactivación de socio
        $socioBaja = $this->createSocio();
        SocioMembresia::create(['id_socio' => $socioBaja->id, 'clave_membresia' => 'IND', 'estado' => 'CAN']);
        $socioBaja->delete();

        $tReactSocio = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_REACTIVACION_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socioBaja->id,
                'claves_membresias' => [],
                'motivo' => 'Motivo reactivacion socio obs1',
            ],
        ], $this->usuarioSistemas->id);
        $service->ejecutarTarea($tReactSocio);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio' => $socioBaja->id,
            'descripcion' => 'Motivo reactivacion socio obs1',
        ]);
    }

    /**
     * Obs 2: REACTIVACION_SOCIO elimina selector de clave_membresia en UI y no agrega membresías extra.
     */
    public function test_reactivacion_socio_en_ui_oculta_membresia_y_no_agrega_membresias_extra(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);

        $socio = $this->createSocio(['nombre' => 'Elena', 'apellido_p' => 'Garro']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'CAN']);
        $socio->delete();

        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_REACTIVACION_SOCIO)
            ->assertDontSeeHtml('id="clave_membresia"')
            ->set('id_socio', $socio->id)
            ->set('motivo', 'Reingreso sin nueva membresía')
            ->call('programar')
            ->assertHasNoErrors();

        $tarea = TareaProgramada::where('tipo_tarea', TareaProgramada::TIPO_REACTIVACION_SOCIO)
            ->latest('id')
            ->first();

        $this->assertNotNull($tarea);
        $this->assertEquals([], $tarea->payload['claves_membresias']);
        $this->assertEquals('Reingreso sin nueva membresía', $tarea->payload['motivo']);

        app(TareaProgramadaService::class)->ejecutarTarea($tarea);

        $this->assertNull($socio->fresh()->deleted_at);
        $membresias = SocioMembresia::where('id_socio', $socio->id)->get();
        $this->assertCount(1, $membresias);
        $this->assertEquals('IND', $membresias->first()->clave_membresia);
        $this->assertEquals('MEN', $membresias->first()->estado);
    }

    /**
     * Obs 3: Selectores dinámicos dependientes del socio en la UI (integrantes, cuotas adicionales y lockers disponibles).
     */
    public function test_ui_carga_selectores_dinamicos_por_socio_para_integrantes_cuotas_y_lockers(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        $socio = $this->createSocio(['nombre' => 'Guillermo', 'apellido_p' => 'Arriaga']);

        $intActivo = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'IntegranteActivoTest',
            'apellido_p_integrante' => 'Prueba',
            'parentesco' => 'Hijo',
        ]);
        $intBaja = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'IntegranteBajaTest',
            'apellido_p_integrante' => 'Prueba',
            'parentesco' => 'Hija',
        ]);
        $intBaja->delete();

        $cuotaMem = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], ['descripcion' => 'Cuota IND', 'monto' => 1500]);
        $cuotaExtra = Cuota::create(['descripcion' => 'Resguardo Carrito Test', 'tipo' => 'FIJA', 'monto' => 350]);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaMem->id]);
        $scExtra = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaExtra->id]);

        $num1 = $this->getAvailableLockerNumber();
        $lockerDisp = Locker::create([
            'numero' => $num1,
            'seccion' => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);
        $lockerOcupado = Locker::create([
            'numero' => $num1 + 1,
            'seccion' => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[1],
            'id_socio_actual' => $socio->id,
        ]);

        // Baja de integrante lista solo activo
        $compBajaInt = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_INTEGRANTE)
            ->set('id_socio', $socio->id);
        $this->assertEquals([$intActivo->id], $compBajaInt->instance()->integrantesSocio->pluck('id')->toArray());
        $compBajaInt->assertSee('IntegranteActivoTest')->assertDontSee('IntegranteBajaTest');

        // Reactivación de integrante lista solo eliminado suavemente
        $compReactInt = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_REACTIVACION_INTEGRANTE)
            ->set('id_socio', $socio->id);
        $this->assertEquals([$intBaja->id], $compReactInt->instance()->integrantesSocio->pluck('id')->toArray());
        $compReactInt->assertSee('IntegranteBajaTest')->assertDontSee('IntegranteActivoTest');

        // Baja cuota fija lista únicamente cuotas adicionales
        $compBajaCuota = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_CUOTA_FIJA)
            ->set('id_socio', $socio->id);
        $this->assertEquals([$scExtra->id], $compBajaCuota->instance()->cuotasFijasAdicionalesSocio->pluck('id')->toArray());

        // Asignación de cuota fija lista lockers DISPONIBLES y excluye OCUPADO
        $compAsigCuota = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA);
        $idsDisponibles = $compAsigCuota->instance()->lockersDisponibles->pluck('id_locker')->toArray();
        $this->assertContains($lockerDisp->id_locker, $idsDisponibles);
        $this->assertNotContains($lockerOcupado->id_locker, $idsDisponibles);
    }

    /**
     * Obs 4: ASIGNACION_MEMBRESIA registra las membresías previas en movimientos_auditoria.datos_anteriores.
     */
    public function test_asignacion_membresia_guarda_membresias_previas_en_datos_anteriores(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        Membresias::firstOrCreate(['clave' => 'TEN'], ['descripcion' => 'TENIS']);

        $socio = $this->createSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        $service = app(TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ASIGNACION_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_membresia' => 'TEN',
                'motivo' => 'Adicional tenis solicitada',
            ],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tarea);

        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ADQUISICION_MEMBRESIA_EXTRA)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals([['clave_membresia' => 'IND', 'estado' => 'MEN']], $audit->datos_anteriores['membresias']);
        $this->assertEquals('TEN', $audit->datos_nuevos['clave_membresia']);
        $this->assertEquals('Adicional tenis solicitada', $audit->descripcion);
    }

    /**
     * Obs 5: BAJA_MEMBRESIA muestra recordatorio en UI e impide eliminar la única membresía activa del socio.
     */
    public function test_baja_membresia_bloquea_unica_membresia_y_muestra_recordatorio_ui(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        Membresias::firstOrCreate(['clave' => 'EVE'], ['descripcion' => 'EVENTUAL']);
        Membresias::firstOrCreate(['clave' => 'FAM'], ['descripcion' => 'FAMILIAR']);

        $socio = $this->createSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        // Recordatorio visual y advertencia en UI
        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_MEMBRESIA)
            ->assertSee('más de 1 membresía activa')
            ->set('id_socio', $socio->id)
            ->assertSee('No es posible dar de baja su única membresía.');

        // Bloqueo en programación
        $tareaService = app(TareaProgramadaService::class);
        try {
            $tareaService->programarTarea([
                'tipo_tarea' => TareaProgramada::TIPO_BAJA_MEMBRESIA,
                'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
                'fecha_programada' => now(),
                'payload' => ['id_socio' => $socio->id, 'clave_membresia' => 'IND'],
            ], $this->usuarioSistemas->id);
            $this->fail('Debió rechazar la programación de baja para la única membresía activa.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('solo aplica para socios con más de 1 membresía', $e->getMessage());
        }

        // Bloqueo en dominio
        $socioService = app(SocioService::class);
        try {
            $socioService->bajaMembresia($socio, 'IND', 'Intento inválido');
            $this->fail('Debió lanzar LogicException en SocioService::bajaMembresia para la única membresía activa.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('única membresía activa', $e->getMessage());
        }

        // Con 2 membresías activas sí permite baja programada de la extra
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'EVE', 'estado' => 'MEN']);
        $tareaValida = $tareaService->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_BAJA_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id, 'clave_membresia' => 'EVE', 'motivo' => 'Cancela extra'],
        ], $this->usuarioSistemas->id);
        $tareaService->ejecutarTarea($tareaValida);

        $this->assertDatabaseMissing('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'EVE']);
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        // Reemplazo en sincronizarMembresias (alta FAM + cancelación IND simultánea) no debe bloquearse falsamente
        $socioService->sincronizarMembresias($socio, ['IND' => 'CAN', 'FAM' => 'MEN'], 'Admin');
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'FAM', 'estado' => 'MEN']);
        $this->assertDatabaseMissing('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'IND']);
    }

    /**
     * Obs 6: BAJA_CUOTA_FIJA admite múltiples cuotas adicionales en una sola tarea y protege cuotas de membresía.
     */
    public function test_baja_cuota_fija_multiple_crea_una_sola_tarea_y_protege_cuotas_de_membresia(): void
    {
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        $socio = $this->createSocio();

        $cuotaMem = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], ['descripcion' => 'Cuota IND', 'monto' => 1500]);
        $cuotaAdic1 = Cuota::create(['descripcion' => 'Resguardo Carrito A', 'tipo' => 'FIJA', 'monto' => 400]);
        $cuotaAdic2 = Cuota::create(['descripcion' => 'Toallas Extra', 'tipo' => 'FIJA', 'monto' => 250]);
        $cuotaLocker = Cuota::create(['descripcion' => 'Renta Locker Baja Multi', 'tipo' => 'FIJA', 'monto' => 300]);

        $locker = Locker::create([
            'numero' => $this->getAvailableLockerNumber(),
            'seccion' => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[1],
            'id_socio_actual' => $socio->id,
        ]);
        HistorialAsignacionLocker::create([
            'id_locker' => $locker->id_locker,
            'id_socio' => $socio->id,
            'nombre' => trim("{$socio->nombre} {$socio->apellido_p}"),
            'fecha_inicio' => now()->subMonth(),
            'fecha_fin' => null,
        ]);

        $scMem = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaMem->id]);
        $sc1 = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaAdic1->id]);
        $sc2 = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaAdic2->id]);
        $sc3 = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaLocker->id, 'id_locker' => $locker->id_locker]);

        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_CUOTA_FIJA)
            ->set('id_socio', $socio->id)
            ->set('id_socio_cuotas', [$sc1->id, $sc2->id, $sc3->id])
            ->set('motivo', 'Baja simultánea de servicios adicionales')
            ->call('programar')
            ->assertHasNoErrors()
            ->assertSee("[{$sc1->id}, {$sc2->id}, {$sc3->id}]");

        $tareas = TareaProgramada::where('tipo_tarea', TareaProgramada::TIPO_BAJA_CUOTA_FIJA)
            ->where('id_usuario_creador', $this->usuarioSistemas->id)
            ->get();

        $this->assertCount(1, $tareas);
        $tarea = $tareas->first();
        $this->assertEquals([$sc1->id, $sc2->id, $sc3->id], $tarea->payload['id_socio_cuotas']);
        $this->assertArrayNotHasKey('id_socio_cuota', $tarea->payload);

        app(TareaProgramadaService::class)->ejecutarTarea($tarea);

        $this->assertSoftDeleted('socios_cuotas', ['id' => $sc1->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $sc2->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $sc3->id]);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $locker->fresh()->estado_actual);
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scMem->id, 'deleted_at' => null]);

        // Intentar programar baja de una cuota ligada a membresía debe fallar
        try {
            app(TareaProgramadaService::class)->programarTarea([
                'tipo_tarea' => TareaProgramada::TIPO_BAJA_CUOTA_FIJA,
                'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
                'fecha_programada' => now(),
                'payload' => ['id_socio' => $socio->id, 'id_socio_cuotas' => [$scMem->id]],
            ], $this->usuarioSistemas->id);
            $this->fail('Debió impedir dar de baja una cuota ligada a membresía.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('vinculada a la membresía', $e->getMessage());
        }
    }

    /**
     * Obs 7: ASIGNACION_CUOTA_FIJA con locker disponible integra LockerService (movimientos_auditoria e historial_asignacion_locker).
     */
    public function test_asignacion_cuota_fija_con_locker_disponible_integra_locker_service(): void
    {
        $socio = $this->createSocio(['nombre' => 'Alejandro', 'apellido_p' => 'Iñarritu', 'apellido_m' => 'Gonzalez']);
        $cuotaLocker = Cuota::create(['descripcion' => 'Renta Locker Mensual', 'tipo' => 'FIJA', 'monto' => 300.00]);

        $locker = Locker::create([
            'numero' => $this->getAvailableLockerNumber(),
            'seccion' => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        $service = app(TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'id_cuota' => $cuotaLocker->id,
                'id_locker' => $locker->id_locker,
                'monto_personalizado' => 280.00,
                'motivo' => 'Asignación programada de locker',
            ],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tarea);

        $locker->refresh();
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[1], $locker->estado_actual);
        $this->assertEquals($socio->id, $locker->id_socio_actual);
        $this->assertEquals('Asignación programada de locker', $locker->observaciones);

        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaLocker->id,
            'id_locker' => $locker->id_locker,
            'monto_personalizado' => 280.00,
        ]);

        $this->assertDatabaseHas('historial_asignacion_locker', [
            'id_locker' => $locker->id_locker,
            'id_socio' => $socio->id,
            'observaciones' => 'Asignación programada de locker',
            'fecha_fin' => null,
        ]);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ASIGNACION_LOCKER,
            'entidad_tipo'    => 'Locker',
            'entidad_id'      => (string) $locker->id_locker,
            'id_socio'        => $socio->id,
            'origen'          => MovimientoAuditoria::ORIGEN_PROGRAMADO,
            'departamento'    => MovimientoAuditoria::DEPTO_SISTEMAS,
            'descripcion'     => 'Asignación programada de locker',
        ]);

        // Un locker ya ocupado no puede volver a programarse para asignación nueva
        try {
            $service->programarTarea([
                'tipo_tarea' => TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA,
                'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
                'fecha_programada' => now(),
                'payload' => [
                    'id_socio' => $socio->id,
                    'id_cuota' => $cuotaLocker->id,
                    'id_locker' => $locker->id_locker,
                ],
            ], $this->usuarioSistemas->id);
            $this->fail('Debió impedir programar asignación sobre un locker ya ocupado.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('no está disponible', $e->getMessage());
        }
    }

    /**
     * Obs 8: El componente UI conserva ciclo_facturacion tras programar una tarea y lo limpia con resetCampos(true).
     */
    public function test_ui_conserva_ciclo_facturacion_tras_programar_tarea_y_limpia_con_reset_total(): void
    {
        $socio = $this->createSocio();

        $component = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('ciclo_facturacion', '2027-03')
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $socio->id)
            ->set('motivo', 'Baja temporal lote marzo 2027')
            ->call('programar')
            ->assertHasNoErrors()
            ->assertSet('ciclo_facturacion', '2027-03')
            ->assertSet('id_socio', null)
            ->assertSet('motivo', null);

        $component->call('resetCampos', true)
            ->assertSet('ciclo_facturacion', now()->format('Y-m'));
    }

    /**
     * Regla de Integrantes: Al cambiar una membresía FAMILIAR por una INDIVIDUAL única,
     * se deben dar de baja automáticamente todos los integrantes activos del socio y desvincular sus lockers.
     */
    public function test_cambio_membresia_familiar_a_individual_da_de_baja_todos_los_integrantes_automaticamente(): void
    {
        Membresias::firstOrCreate(['clave' => 'FAM'], ['descripcion' => 'FAMILIAR']);
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);

        $socio = $this->createSocio(['nombre' => 'Fernando', 'apellido_p' => 'Soler', 'apellido_m' => 'Test']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'FAM', 'estado' => 'MEN']);

        $int1 = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Familiar Uno',
            'apellido_p_integrante' => 'Soler',
            'parentesco' => 'Cónyuge',
        ]);
        $int2 = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Familiar Dos',
            'apellido_p_integrante' => 'Soler',
            'parentesco' => 'Hijo',
        ]);

        // UI debe mostrar advertencia de pérdida total de integrantes al seleccionar cambio FAM -> IND
        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_MEMBRESIA)
            ->set('id_socio', $socio->id)
            ->set('clave_anterior', 'FAM')
            ->set('nueva_clave', 'IND')
            ->assertSee('Impacto en Integrantes:')
            ->assertSee('se darán de baja automáticamente los 2 integrante(s) activo(s)');

        $service = app(TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_CAMBIO_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_anterior' => 'FAM',
                'nueva_clave' => 'IND',
                'motivo' => 'Cambio programado de familiar a individual',
            ],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tarea);

        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $int1->id]);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $int2->id]);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            'entidad_id' => $int1->id,
            'id_socio' => $socio->id,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            'entidad_id' => $int2->id,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * Regla de Integrantes: Al dar de baja una membresía dejando al socio con Doble Individual,
     * conserva únicamente el 1° integrante registrado (orderBy id) y da de baja el resto.
     */
    public function test_baja_membresia_que_deja_doble_individual_conserva_solo_primer_integrante_y_advierte_en_ui(): void
    {
        Membresias::firstOrCreate(['clave' => 'FAM'], ['descripcion' => 'FAMILIAR']);
        Membresias::firstOrCreate(['clave' => 'IND'], ['descripcion' => 'INDIVIDUAL']);
        Membresias::firstOrCreate(['clave' => 'IND2'], ['descripcion' => 'INDIVIDUAL ADICIONAL']);

        $socio = $this->createSocio(['nombre' => 'Maria', 'apellido_p' => 'Felix']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'FAM', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND2', 'estado' => 'MEN']);

        $int1 = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Primero',
            'apellido_p_integrante' => 'Felix',
            'parentesco' => 'Hijo',
        ]);
        $int2 = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Segundo',
            'apellido_p_integrante' => 'Felix',
            'parentesco' => 'Hija',
        ]);
        $int3 = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Tercero',
            'apellido_p_integrante' => 'Felix',
            'parentesco' => 'Sobrino',
        ]);

        // UI debe advertir que se conservará al 1° integrante y se darán de baja 2 excedentes
        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_MEMBRESIA)
            ->set('id_socio', $socio->id)
            ->set('clave_membresia', 'FAM')
            ->assertSee('Impacto en Integrantes:')
            ->assertSee('Advertencia de Doble Membresía Individual:')
            ->assertSee('se darán de baja los 2 integrante(s) adicional(es)');

        $service = app(TareaProgramadaService::class);
        $tarea = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_BAJA_MEMBRESIA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => [
                'id_socio' => $socio->id,
                'clave_membresia' => 'FAM',
                'motivo' => 'Baja familiar conservando doble individual',
            ],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tarea);

        $this->assertDatabaseMissing('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => 'FAM']);
        $this->assertDatabaseHas('integrantes_socios', ['id' => $int1->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $int2->id]);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $int3->id]);
    }

    /**
     * Regla de Integrantes en BAJA_TEMPORAL_SOCIO con multi-membresía:
     * - Si la membresía de mayor costo remanente es INDIVIDUAL, da de baja los integrantes activos.
     * - Si la membresía de mayor costo remanente es FAMILIAR (no individual), conserva los integrantes activos.
     */
    public function test_baja_temporal_socio_multi_membresia_elimina_integrantes_si_mayor_costo_es_individual_y_conserva_si_es_familiar(): void
    {
        // Catálogos aislados con montos deterministas
        Membresias::firstOrCreate(['clave' => 'TFAM1'], ['descripcion' => 'TEST FAMILIAR MENOR']);
        Membresias::firstOrCreate(['clave' => 'TIND1'], ['descripcion' => 'TEST INDIVIDUAL MAYOR']);
        Cuota::firstOrCreate(['clave_membresia' => 'TFAM1', 'tipo' => 'MEN'], ['descripcion' => 'Cuota TFAM1', 'monto' => 1600.00]);
        Cuota::firstOrCreate(['clave_membresia' => 'TIND1', 'tipo' => 'MEN'], ['descripcion' => 'Cuota TIND1', 'monto' => 3900.00]);

        Membresias::firstOrCreate(['clave' => 'TIND2'], ['descripcion' => 'TEST INDIVIDUAL MENOR']);
        Membresias::firstOrCreate(['clave' => 'TFAM2'], ['descripcion' => 'TEST FAMILIAR MAYOR']);
        Cuota::firstOrCreate(['clave_membresia' => 'TIND2', 'tipo' => 'MEN'], ['descripcion' => 'Cuota TIND2', 'monto' => 1500.00]);
        Cuota::firstOrCreate(['clave_membresia' => 'TFAM2', 'tipo' => 'MEN'], ['descripcion' => 'Cuota TFAM2', 'monto' => 7500.00]);

        $service = app(TareaProgramadaService::class);

        // ---------------------------------------------------------------------
        // Escenario A: Mayor costo es INDIVIDUAL (TIND1 $3,900 > TFAM1 $1,600)
        // ---------------------------------------------------------------------
        $socioA = $this->createSocio(['nombre' => 'SocioA', 'apellido_p' => 'BajaTemp']);
        SocioMembresia::create(['id_socio' => $socioA->id, 'clave_membresia' => 'TFAM1', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socioA->id, 'clave_membresia' => 'TIND1', 'estado' => 'MEN']);

        $intA1 = IntegrantesSocio::create(['id_socio' => $socioA->id, 'nombre_integrante' => 'IntA1', 'apellido_p_integrante' => 'Test', 'parentesco' => 'Hijo']);
        $intA2 = IntegrantesSocio::create(['id_socio' => $socioA->id, 'nombre_integrante' => 'IntA2', 'apellido_p_integrante' => 'Test', 'parentesco' => 'Hija']);

        // UI debe mostrar la advertencia de pérdida de integrantes en BAJA_TEMPORAL_SOCIO
        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $socioA->id)
            ->assertSee('Impacto en Integrantes:')
            ->assertSee('TIND1')
            ->assertSee('se darán de baja automáticamente sus 2 integrante(s) activo(s)');

        $tareaA = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socioA->id, 'motivo' => 'Baja temporal socio A'],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tareaA);

        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socioA->id, 'clave_membresia' => 'TIND1', 'estado' => 'CAN']);
        $this->assertDatabaseMissing('socios_membresias', ['id_socio' => $socioA->id, 'clave_membresia' => 'TFAM1']);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $intA1->id]);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $intA2->id]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            'entidad_id' => $intA1->id,
            'id_socio' => $socioA->id,
        ]);

        // ---------------------------------------------------------------------
        // Escenario B: Mayor costo es FAMILIAR (TFAM2 $7,500 > TIND2 $1,500)
        // ---------------------------------------------------------------------
        $socioB = $this->createSocio(['nombre' => 'SocioB', 'apellido_p' => 'BajaTemp']);
        SocioMembresia::create(['id_socio' => $socioB->id, 'clave_membresia' => 'TIND2', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socioB->id, 'clave_membresia' => 'TFAM2', 'estado' => 'MEN']);

        $intB1 = IntegrantesSocio::create(['id_socio' => $socioB->id, 'nombre_integrante' => 'IntB1', 'apellido_p_integrante' => 'Test', 'parentesco' => 'Hijo']);
        $intB2 = IntegrantesSocio::create(['id_socio' => $socioB->id, 'nombre_integrante' => 'IntB2', 'apellido_p_integrante' => 'Test', 'parentesco' => 'Hija']);

        // UI no debe mostrar advertencia de pérdida de integrantes
        Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $socioB->id)
            ->assertDontSee('Impacto en Integrantes:');

        $tareaB = $service->programarTarea([
            'tipo_tarea' => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socioB->id, 'motivo' => 'Baja temporal socio B'],
        ], $this->usuarioSistemas->id);

        $service->ejecutarTarea($tareaB);

        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socioB->id, 'clave_membresia' => 'TFAM2', 'estado' => 'CAN']);
        $this->assertDatabaseMissing('socios_membresias', ['id_socio' => $socioB->id, 'clave_membresia' => 'TIND2']);
        $this->assertDatabaseHas('integrantes_socios', ['id' => $intB1->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('integrantes_socios', ['id' => $intB2->id, 'deleted_at' => null]);
    }
}
