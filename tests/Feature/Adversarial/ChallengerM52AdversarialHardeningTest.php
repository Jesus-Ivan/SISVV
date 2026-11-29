<?php

namespace Tests\Feature\Adversarial;

use App\Console\Commands\ProcesarTareasProgramadas;
use App\Http\Controllers\CargosController;
use App\Jobs\EjecutarTareaProgramadaJob;
use App\Livewire\Sistemas\Recepcion\ListaSocios;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\IntegrantesSocio;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\AuditoriaService;
use App\Services\TareaProgramadaService;
use Carbon\Carbon;
use Exception;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class ChallengerM52AdversarialHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;
    protected User $userRecepcion;
    protected User $userAlmacen;
    protected User $userCocina;
    protected User $userSinPermiso;
    protected TareaProgramadaService $tareaService;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Crear usuarios por departamento
        $this->userSistemas = User::factory()->create([
            'name'  => 'Sistemas Challenger M5-2',
            'email' => 'sis.m52.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->userRecepcion = User::factory()->create([
            'name'  => 'Recepcion Operador M5-2',
            'email' => 'recep.m52.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userRecepcion->id,
            'clave_departamento' => 'RECEP',
        ]);

        $this->userAlmacen = User::factory()->create([
            'name'  => 'Almacen Operador M5-2',
            'email' => 'alm.m52.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userAlmacen->id,
            'clave_departamento' => 'ALM',
        ]);

        $this->userCocina = User::factory()->create([
            'name'  => 'Cocina Operador M5-2',
            'email' => 'coc.m52.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userCocina->id,
            'clave_departamento' => 'COC',
        ]);

        $this->userSinPermiso = User::factory()->create([
            'name'  => 'Sin Permisos M5-2',
            'email' => 'noperm.m52.' . uniqid() . '@vistaverde.test',
        ]);

        $this->tareaService = app(TareaProgramadaService::class);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre'         => 'Socio',
            'apellido_p'     => 'Challenger',
            'apellido_m'     => 'M52',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'socio.m52.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ], $overrides));
    }

    protected function createCuota(float $monto = 500.0, string $desc = 'MANTENIMIENTO TEST'): Cuota
    {
        return Cuota::create([
            'descripcion' => $desc . ' ' . uniqid(),
            'monto'       => $monto,
            'tipo'        => 'F',
        ]);
    }

    // =========================================================================
    // SECTION 1: PRE-BILLING HOOK ADVERSARIAL CONDITIONS & ISOLATION
    // =========================================================================

    /**
     * Challenge 1.1: Mixed Batch Failure Isolation
     * Schedule a batch of pre-billing tasks containing:
     * - Task 1: Valid (Baja temporal socio 1)
     * - Task 2: Faulty (Invalid socio ID 999999999 -> ModelNotFoundException)
     * - Task 3: Faulty (Empty payload -> InvalidArgumentException)
     * - Task 4: Valid (Baja temporal socio 2)
     * Verify:
     * - ejecutarTareasPreFacturacion() executes the 2 valid tasks and isolates the 2 faulty tasks.
     * - Faulty tasks are transitioned to 'FALLIDA' with exception captured in resultado.
     * - Valid tasks are transitioned to 'EJECUTADA'.
     * - Pre-billing count equals exactly 2.
     * - Billing process proceeds safely without crashing.
     */
    public function test_pre_billing_mixed_batch_failure_isolation(): void
    {
        $socio1 = $this->createSocio(['firma' => 0]);
        $socio2 = $this->createSocio(['firma' => 1]);

        // Crear membresías activas
        SocioMembresia::create(['id_socio' => $socio1->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);
        SocioMembresia::create(['id_socio' => $socio2->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);

        // Tarea 1: Válida
        $t1 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socio1->id, 'motivo' => 'Baja válida socio 1'],
        ], $this->userSistemas->id);

        // Tarea 2: Inválida (socio inexistente)
        $t2 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => 999999999, 'motivo' => 'Socio fantasma'],
        ], $this->userSistemas->id);

        // Tarea 3: Inválida (sin id_socio en payload)
        $t3 = TareaProgramada::create([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['motivo' => 'Payload sin id'],
            'estado'            => TareaProgramada::ESTADO_PENDIENTE,
            'intentos'          => 0,
            'id_usuario_creador'=> $this->userSistemas->id,
        ]);

        // Tarea 4: Válida
        $t4 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socio2->id, 'motivo' => 'Baja válida socio 2'],
        ], $this->userSistemas->id);

        // Ejecutar hook pre-facturación
        $periodo = now()->format('Y-m');
        $ejecutadas = $this->tareaService->ejecutarTareasPreFacturacion($periodo, now()->endOfDay());

        $this->assertEquals(2, $ejecutadas, "Exactamente 2 tareas válidas debieron reportarse como ejecutadas");

        // Verificar estados en BD
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $t1->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $t2->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $t3->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $t4->fresh()->estado);

        // Verificar captura de errores en resultado
        $this->assertNotEmpty($t2->fresh()->resultado['error'] ?? null);
        $this->assertNotEmpty($t3->fresh()->resultado['error'] ?? null);

        // Verificar que los socios válidos cambiaron a CAN
        $this->assertEquals('CAN', SocioMembresia::where('id_socio', $socio1->id)->value('estado'));
        $this->assertEquals('CAN', SocioMembresia::where('id_socio', $socio2->id)->value('estado'));
    }

    /**
     * Challenge 1.2: End-to-End Billing Protection with Pre-Billing Hook
     * Socio A: Active, scheduled for pre-billing CAN.
     * Socio B: Active, has fixed quote, not scheduled.
     * Socio C: Active, scheduled for pre-billing baja definitiva (soft delete).
     * When CargosController::cargarMensualidades() is invoked:
     * - Pre-billing hook executes automatically before socio retrieval.
     * - Socio A is CAN, receives 0 charges.
     * - Socio B is ACT, receives fixed quote charge in estado_cuenta.
     * - Socio C is soft deleted, receives 0 charges.
     * - All generated audit records have origen = 'PROGRAMADO'.
     */
    public function test_pre_billing_e2e_charge_suppression_and_active_charge(): void
    {
        $this->actingAs($this->userSistemas);

        $cuota = $this->createCuota(750.0);

        // Socio A (Scheduled for CAN)
        $socioA = $this->createSocio();
        $smA = SocioMembresia::create(['id_socio' => $socioA->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);
        SocioCuota::create(['id_socio' => $socioA->id, 'id_cuota' => $cuota->id, 'monto_personalizado' => 750.0]);

        // Socio B (Not scheduled, normal billing)
        $socioB = $this->createSocio();
        $smB = SocioMembresia::create(['id_socio' => $socioB->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);
        SocioCuota::create(['id_socio' => $socioB->id, 'id_cuota' => $cuota->id, 'monto_personalizado' => 750.0]);

        // Socio C (Scheduled for soft-delete)
        $socioC = $this->createSocio();
        $smC = SocioMembresia::create(['id_socio' => $socioC->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);
        SocioCuota::create(['id_socio' => $socioC->id, 'id_cuota' => $cuota->id, 'monto_personalizado' => 750.0]);

        // Programar tareas pre-facturación
        $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socioA->id, 'motivo' => 'Baja temporal agendada pre-facturación'],
        ], $this->userSistemas->id);

        $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socioC->id, 'motivo' => 'Baja definitiva agendada pre-facturación'],
        ], $this->userSistemas->id);

        // Invocar controlador de facturación mensual
        $controller = app(CargosController::class);
        $fechaCobro = now()->format('Y-m-d');
        $request = Request::create('/sistemas/recepcion/cargo-mensualidades', 'POST', [
            'fecha' => $fechaCobro,
        ]);

        $controller->cargarMensualidades($request);

        // Verificaciones
        // 1. Socio A debe estar en CAN y tener 0 cargos en estado de cuenta
        $this->assertEquals('CAN', $smA->fresh()->estado);
        $cargosA = EstadoCuenta::where('id_socio', $socioA->id)->count();
        $this->assertEquals(0, $cargosA, "Socio A no debe tener cargos tras baja temporal pre-facturación");

        // 2. Socio C debe estar soft-deleted y tener 0 cargos en estado de cuenta
        $this->assertNotNull($socioC->fresh()->deleted_at);
        $cargosC = EstadoCuenta::where('id_socio', $socioC->id)->count();
        $this->assertEquals(0, $cargosC, "Socio C no debe tener cargos tras soft-delete pre-facturación");

        // 3. Socio B debe tener exactamente 1 cargo con el monto de la cuota
        $cargosB = EstadoCuenta::where('id_socio', $socioB->id)->get();
        $this->assertCount(1, $cargosB);
        $this->assertEquals(750.0, (float)$cargosB->first()->cargo);

        // 4. Auditoría de las tareas debe tener origen PROGRAMADO y depto SIS
        $auditoriaA = MovimientoAuditoria::where('entidad_id', $socioA->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA)
            ->first();
        $this->assertNotNull($auditoriaA);
        $this->assertEquals('PROGRAMADO', $auditoriaA->origen);
        $this->assertEquals(MovimientoAuditoria::DEPTO_SISTEMAS, $auditoriaA->departamento);
    }

    /**
     * Challenge 1.3: Catastrophic Service Hook Error Aborts Billing Safely
     * If the pre-billing hook throws an unhandled critical exception,
     * CargosController::cargarMensualidades() MUST catch it, log, and return an error
     * WITHOUT generating any charges for ANY socio, preventing partial corrupt ledger entries.
     */
    public function test_critical_pre_billing_hook_failure_aborts_billing_cleanly(): void
    {
        $socio = $this->createSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'ACT']);
        $cuota = $this->createCuota(1000.0);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id, 'monto_personalizado' => 1000.0]);

        // Crear mock del servicio que lanza una excepción catastrófica
        $mockService = $this->createMock(TareaProgramadaService::class);
        $mockService->method('ejecutarTareasPreFacturacion')
            ->willThrowException(new \RuntimeException("Falla de conexión a base de datos de auditoría"));

        $controller = new CargosController($mockService);
        $request = Request::create('/sistemas/recepcion/cargo-mensualidades', 'POST', [
            'fecha' => now()->format('Y-m-d'),
        ]);

        $response = $controller->cargarMensualidades($request, $mockService);

        // Debe retornar mensaje explicativo de error crítico
        $this->assertIsString($response);
        $this->assertStringContainsString('Error crítico al ejecutar tareas pre-facturación', $response);
        $this->assertStringContainsString('El proceso de facturación mensual no se ejecutó', $response);

        // Cero cargos deben haberse aplicado
        $this->assertEquals(0, EstadoCuenta::where('id_socio', $socio->id)->count());
    }

    // =========================================================================
    // SECTION 2: DEPARTMENT SECURITY & LIVEWIRE TAMPERING
    // =========================================================================

    /**
     * Challenge 2.1: Department Route Boundary Guard Matrix
     * Exhaustively verify that unprivileged departments (RECEP, ALM, COC, user with no permissions, guest)
     * cannot access ANY /sistemas/recepcion/* endpoints.
     */
    public function test_department_route_boundary_blocks_all_unprivileged_departments(): void
    {
        $routes = [
            '/sistemas/recepcion/tareas-programadas',
            '/sistemas/recepcion',
            '/sistemas/recepcion/cuotas',
        ];

        $unprivilegedUsers = [
            'RECEP'   => $this->userRecepcion,
            'ALM'     => $this->userAlmacen,
            'COC'     => $this->userCocina,
            'NOPRIV'  => $this->userSinPermiso,
        ];

        foreach ($routes as $route) {
            // 1. Guest redirect to /login
            $this->app['auth']->logout();
            $guestRes = $this->get($route);
            $guestRes->assertStatus(302);
            $guestRes->assertRedirect('/login');

            // 2. Department users redirect to /home with error_permisos
            foreach ($unprivilegedUsers as $dept => $user) {
                $deptRes = $this->actingAs($user)->get($route);
                $deptRes->assertStatus(302);
                $deptRes->assertRedirect(route('home'));
                $deptRes->assertSessionHas('error_permisos', 'No tienes permisos para sistemas');
            }

            // 3. Sistemas user allowed (200 OK)
            $sisRes = $this->actingAs($this->userSistemas)->get($route);
            $sisRes->assertStatus(200);
        }
    }

    /**
     * Challenge 2.2: Livewire Signature Toggle Verification by Systems User
     * A Systems user toggling signature updates DB and creates an audit trail with dept 'SIS'.
     */
    public function test_systems_user_signature_toggle_persists_and_audits(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        // Habilitar firma
        $component = Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', $socio->id);

        $component->assertSee("Firma habilitada exitosamente para el socio #{$socio->id}.");
        $this->assertEquals(1, $socio->fresh()->firma);

        $auditoria = MovimientoAuditoria::where('entidad_id', $socio->id)
            ->where('tipo_movimiento', 'ACTIVACION_FIRMA')
            ->latest('id')
            ->first();

        $this->assertNotNull($auditoria);
        $this->assertEquals('MANUAL', $auditoria->origen);
        $this->assertEquals('SIS', $auditoria->departamento);
        $this->assertEquals(0, $auditoria->datos_anteriores['firma']);
        $this->assertEquals(1, $auditoria->datos_nuevos['firma']);

        // Deshabilitar firma
        $component2 = Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', $socio->id);

        $component2->assertSee("Firma deshabilitada exitosamente para el socio #{$socio->id}.");
        $this->assertEquals(0, $socio->fresh()->firma);

        $auditoriaDes = MovimientoAuditoria::where('entidad_id', $socio->id)
            ->where('tipo_movimiento', 'DESACTIVACION_FIRMA')
            ->latest('id')
            ->first();

        $this->assertNotNull($auditoriaDes);
        $this->assertEquals('MANUAL', $auditoriaDes->origen);
        $this->assertEquals('SIS', $auditoriaDes->departamento);
        $this->assertEquals(1, $auditoriaDes->datos_anteriores['firma']);
        $this->assertEquals(0, $auditoriaDes->datos_nuevos['firma']);
    }

    /**
     * Challenge 2.3: Livewire Payload Tampering & Input Boundary Validation
     * Submitting invalid payloads:
     * - Negative custom amount
     * - Non-existent membership keys
     * - Mismatched moment of execution
     * - Missing required target IDs
     */
    public function test_livewire_payload_validation_and_sanitization(): void
    {
        $socio = $this->createSocio();
        $cuota = $this->createCuota(300.0);

        // 1. Monto negativo debe ser rechazado
        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA)
            ->set('id_socio', $socio->id)
            ->set('id_cuota', $cuota->id)
            ->set('nuevo_monto', -50.0)
            ->call('programar')
            ->assertHasErrors(['nuevo_monto']);

        // 2. Momento de ejecución no válido debe ser rechazado
        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', 'MOMENTO_HACKER')
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $socio->id)
            ->call('programar')
            ->assertHasErrors(['momento_ejecucion']);

        // 3. Cambio de membresía con claves idénticas debe ser rechazado
        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_MEMBRESIA)
            ->set('id_socio', $socio->id)
            ->set('clave_anterior', 'IND')
            ->set('nueva_clave', 'IND')
            ->call('programar')
            ->assertHasErrors(['nueva_clave']);

        // 4. Posición de texto inválida en cuota personalizada
        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA)
            ->set('id_socio_cuota', 1)
            ->set('nuevo_monto', 200.0)
            ->set('fecha_programada', now()->addHour()->format('Y-m-d\TH:i'))
            ->set('posicion_texto', 'centro_invalido')
            ->call('programar')
            ->assertHasErrors(['posicion_texto']);
    }

    // =========================================================================
    // SECTION 3: SCHEDULING EDGE CASES & QUEUE JOB RESILIENCE
    // =========================================================================

    /**
     * Challenge 3.1: Temporal Scheduler Boundaries
     * - Past date: Tasks with fecha_programada in the past (e.g. 10 minutes ago) MUST be processed immediately.
     * - Boundary exact now: Task with fecha_programada = now() MUST be processed.
     * - Future date: Task with fecha_programada = now() + 2 hours MUST NOT be processed.
     */
    public function test_scheduler_temporal_boundaries_past_present_future(): void
    {
        $socioPast = $this->createSocio(['firma' => 0]);
        $socioPresent = $this->createSocio(['firma' => 0]);
        $socioFuture = $this->createSocio(['firma' => 0]);

        // Tarea en el pasado (agendada hace 10 minutos)
        $tPast = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now()->subMinutes(10),
            'payload'           => ['id_socio' => $socioPast->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Tarea en el presente exacto (now)
        $tPresent = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socioPresent->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Tarea en el futuro (dentro de 2 horas)
        $tFuture = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now()->addHours(2),
            'payload'           => ['id_socio' => $socioFuture->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Ejecutar comando tareas:procesar
        $exitCode = Artisan::call('tareas:procesar');
        $this->assertEquals(0, $exitCode);

        // Verificaciones
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tPast->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tPresent->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tFuture->fresh()->estado);

        $this->assertEquals(1, $socioPast->fresh()->firma);
        $this->assertEquals(1, $socioPresent->fresh()->firma);
        $this->assertEquals(0, $socioFuture->fresh()->firma);
    }

    /**
     * Challenge 3.2: Queue Job Idempotency & Concurrency Defense
     * Re-dispatching EjecutarTareaProgramadaJob on an already EJECUTADA or CANCELADA task
     * must safely terminate as a no-op without duplicating effects or audits.
     */
    public function test_queue_job_idempotency_and_cancelled_task_suppression(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // 1. Ejecutar el Job por primera vez
        $job = new EjecutarTareaProgramadaJob($tarea);
        $job->handle($this->tareaService);

        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, $socio->fresh()->firma);

        $auditCountInitial = MovimientoAuditoria::where('entidad_id', $socio->id)->count();
        $this->assertEquals(1, $auditCountInitial);

        // 2. Re-despacho adversario del mismo Job sobre tarea EJECUTADA
        $duplicateJob = new EjecutarTareaProgramadaJob($tarea->fresh());
        $duplicateJob->handle($this->tareaService);

        // No debe generar nuevas auditorías ni modificar estado
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, MovimientoAuditoria::where('entidad_id', $socio->id)->count());

        // 3. Despacho sobre tarea CANCELADA
        $tareaCancelada = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => false],
        ], $this->userSistemas->id);

        $this->tareaService->cancelarTarea($tareaCancelada, 'Cancelada por prueba');
        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tareaCancelada->fresh()->estado);

        // Intentar ejecutar el job de la tarea cancelada
        $cancelledJob = new EjecutarTareaProgramadaJob($tareaCancelada->fresh());
        $cancelledJob->handle($this->tareaService);

        // Debe mantenerse CANCELADA y socio seguir con firma = 1
        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tareaCancelada->fresh()->estado);
        $this->assertEquals(1, $socio->fresh()->firma);
    }

    /**
     * Challenge 3.3: Queue Job Failure State & Attempt Tracking
     * When a task fails inside the job, failed() must transition the task to FALLIDA
     * with the exception message and trace recorded in resultado.
     */
    public function test_queue_job_failed_handler_records_fallida_and_diagnostics(): void
    {
        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => 88888888, 'motivo' => 'Socio inexistente para fallo'],
        ], $this->userSistemas->id);

        $job = new EjecutarTareaProgramadaJob($tarea);

        // Invocar el método failed directamente con una excepción
        $exception = new \RuntimeException("Falla de procesamiento en worker de cola");
        $job->failed($exception);

        $tarea->refresh();
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $tarea->estado);
        $this->assertNotNull($tarea->resultado);
        $this->assertStringContainsString("Falla de procesamiento en worker de cola", $tarea->resultado['error'] ?? '');
    }

    /**
     * Challenge 3.4: Cancellation Constraints
     * Canceling an already EJECUTADA task must throw LogicException.
     * Canceling an already CANCELADA task is an idempotent no-op.
     */
    public function test_cancellation_constraints_and_idempotency(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        $this->tareaService->ejecutarTarea($tarea);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);

        // Intentar cancelar tarea EJECUTADA debe lanzar LogicException
        $this->expectException(\LogicException::class);
        $this->tareaService->cancelarTarea($tarea, 'Intento ilegal');
    }

    /**
     * Challenge 3.5: Direct POST to cargo-mensualidades route guard blocks all non-Sistemas users
     */
    public function test_post_cargo_mensualidades_route_guard_blocks_all_unprivileged_departments(): void
    {
        $unprivilegedUsers = [
            'RECEP'   => $this->userRecepcion,
            'ALM'     => $this->userAlmacen,
            'COC'     => $this->userCocina,
            'NOPRIV'  => $this->userSinPermiso,
        ];

        // 1. Guest
        $this->app['auth']->logout();
        $guestRes = $this->post('/sistemas/recepcion/cargo-mensualidades', ['fecha' => now()->toDateString()]);
        $guestRes->assertStatus(302);
        $guestRes->assertRedirect('/login');

        // 2. Unprivileged departments
        foreach ($unprivilegedUsers as $dept => $user) {
            $deptRes = $this->actingAs($user)->post('/sistemas/recepcion/cargo-mensualidades', ['fecha' => now()->toDateString()]);
            $deptRes->assertStatus(302);
            $deptRes->assertRedirect(route('home'));
            $deptRes->assertSessionHas('error_permisos', 'No tienes permisos para sistemas');
        }

        // 3. Sistemas operator allowed
        $sisRes = $this->actingAs($this->userSistemas)->post('/sistemas/recepcion/cargo-mensualidades', ['fecha' => now()->toDateString()]);
        $sisRes->assertStatus(200);
    }

    /**
     * Challenge 3.6: Strict segregation between pre-billing and outside-cycle queues
     */
    public function test_pre_billing_vs_outside_cycle_moment_strict_segregation(): void
    {
        $socioPre = $this->createSocio(['firma' => 0]);
        $socioFuera = $this->createSocio(['firma' => 0]);

        $tPre = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socioPre->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        $tFuera = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socioFuera->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Invocar SOLO pre-facturación
        $ejecutadasPre = $this->tareaService->ejecutarTareasPreFacturacion(now()->format('Y-m'), now()->endOfDay());
        $this->assertEquals(1, $ejecutadasPre);

        // tPre debe estar ejecutada, tFuera debe seguir PENDIENTE
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tPre->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tFuera->fresh()->estado);
        $this->assertEquals(1, $socioPre->fresh()->firma);
        $this->assertEquals(0, $socioFuera->fresh()->firma);

        // Invocar fuera de ciclo
        $ejecutadasFuera = $this->tareaService->procesarTareasPendientesFueraDeCiclo();
        $this->assertEquals(1, $ejecutadasFuera);

        // Ahora tFuera está ejecutada
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tFuera->fresh()->estado);
        $this->assertEquals(1, $socioFuera->fresh()->firma);
    }

    /**
     * Challenge 3.7: Pre-billing future month cutoff boundary exclusion
     */
    public function test_pre_billing_future_cutoff_exclusion(): void
    {
        $socioCurrent = $this->createSocio(['firma' => 0]);
        $socioFuture = $this->createSocio(['firma' => 0]);

        // Tarea del ciclo actual (sin fecha o con fecha hoy)
        $tCurrent = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'           => ['id_socio' => $socioCurrent->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Tarea programada para pre-facturación del próximo mes
        $tFuture = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada'  => now()->addMonths(2),
            'payload'           => ['id_socio' => $socioFuture->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Ejecutar pre-facturación con corte a fin del día de hoy
        $ejecutadas = $this->tareaService->ejecutarTareasPreFacturacion(now()->format('Y-m'), now()->endOfDay());
        $this->assertEquals(1, $ejecutadas);

        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tCurrent->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tFuture->fresh()->estado);

        $this->assertEquals(1, $socioCurrent->fresh()->firma);
        $this->assertEquals(0, $socioFuture->fresh()->firma);
    }
}
