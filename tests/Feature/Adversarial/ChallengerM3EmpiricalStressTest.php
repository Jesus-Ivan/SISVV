<?php

namespace Tests\Feature\Adversarial;

use App\Http\Controllers\CargosController;
use App\Jobs\EjecutarTareaProgramadaJob;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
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
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

class ChallengerM3EmpiricalStressTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;
    protected User $userRecepcion;
    protected TareaProgramadaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSistemas = User::factory()->create([
            'name' => 'Sistemas Admin',
            'email' => 'sistemas.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->userRecepcion = User::factory()->create([
            'name' => 'Recepcion Operador',
            'email' => 'recepcion.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userRecepcion->id,
            'clave_departamento' => 'REC',
        ]);

        $this->actingAs($this->userSistemas);
        $this->service = app(TareaProgramadaService::class);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Stress',
            'apellido_p' => 'Test',
            'apellido_m' => 'M3',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'stress.' . uniqid() . '@vistaverde.test',
            'firma' => 0,
        ], $overrides));
    }

    /**
     * Requirement 1: Idempotency Test
     * Re-executing an already EJECUTADA or CANCELADA task must be a no-op,
     * must not re-trigger domain effects, and must not generate duplicate audit records.
     */
    public function test_idempotency_reexecuting_ejecutada_or_cancelada_is_noop(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        // 1. Program and execute initial task
        $tarea = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        $this->service->ejecutarTarea($tarea);

        // Verification after first execution
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, $socio->fresh()->firma);
        $this->assertEquals(1, $tarea->fresh()->intentos);

        $auditCountAfterFirst = MovimientoAuditoria::where('entidad_tipo', 'Socio')
            ->where('entidad_id', $socio->id)
            ->where('origen', 'PROGRAMADO')
            ->count();
        $this->assertGreaterThanOrEqual(1, $auditCountAfterFirst);

        // 2. Adversarial Re-execution via Service: must be no-op
        $this->service->ejecutarTarea($tarea);

        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, $tarea->fresh()->intentos, 'Intentos must NOT increase on idempotent re-execution');
        $auditCountAfterSecond = MovimientoAuditoria::where('entidad_tipo', 'Socio')
            ->where('entidad_id', $socio->id)
            ->where('origen', 'PROGRAMADO')
            ->count();
        $this->assertEquals($auditCountAfterFirst, $auditCountAfterSecond, 'No duplicate audit rows allowed for idempotent re-execution');

        // 3. Adversarial Re-execution via Queue Job: must also be no-op
        EjecutarTareaProgramadaJob::dispatchSync($tarea);

        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, $tarea->fresh()->intentos);

        // 4. Test CANCELADA task idempotency
        $tareaCancelada = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->addDay(),
            'payload' => ['id_socio' => $socio->id, 'habilitar' => false],
        ], $this->userSistemas->id);

        $this->service->cancelarTarea($tareaCancelada, 'Prueba de cancelacion');
        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tareaCancelada->fresh()->estado);

        // Reset socio firma to 1 to verify whether canceled task modifies it
        $socio->update(['firma' => 1]);

        // Attempt execution of CANCELADA task via service
        $this->service->ejecutarTarea($tareaCancelada);

        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tareaCancelada->fresh()->estado);
        $this->assertEquals(1, $socio->fresh()->firma, 'Canceled task must not alter socio firma');

        // Attempt execution of CANCELADA task via queue job
        EjecutarTareaProgramadaJob::dispatchSync($tareaCancelada);

        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tareaCancelada->fresh()->estado);
        $this->assertEquals(1, $socio->fresh()->firma);
    }

    /**
     * Requirement 2: Failure Resilience & Batch Fault Isolation
     * In a batch containing an invalid task (task #1, non-existent socio) and a valid task (task #2),
     * task #1 must transition to FALLIDA with error details,
     * while task #2 executes successfully to EJECUTADA without stopping the batch.
     */
    public function test_failure_resilience_batch_isolates_faulty_task_and_completes_valid_task(): void
    {
        $socioValido = $this->createSocio(['firma' => 0]);

        // Tarea #1: Inválida (socio ID inexistente)
        $tareaInvalida = $this->service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => ['id_socio' => 999999999],
        ], $this->userSistemas->id);

        // Tarea #2: Válida
        $tareaValida = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinute(),
            'payload' => ['id_socio' => $socioValido->id, 'habilitar' => true],
        ], $this->userSistemas->id);

        // Ejecutar procesamiento por lote fuera de ciclo
        $ejecutadas = $this->service->procesarTareasPendientesFueraDeCiclo();

        // Verificaciones
        $this->assertEquals(1, $ejecutadas, 'El lote debe reportar exactamente 1 tarea exitosa');

        // Tarea #1 debe ser FALLIDA con registro de error en campo resultado
        $tareaInvalidaRefrescada = $tareaInvalida->fresh();
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $tareaInvalidaRefrescada->estado);
        $this->assertNotNull($tareaInvalidaRefrescada->resultado);
        $this->assertArrayHasKey('error', $tareaInvalidaRefrescada->resultado);
        $this->assertNotEmpty($tareaInvalidaRefrescada->resultado['error']);

        // Tarea #2 debe ser EJECUTADA y su efecto aplicado
        $tareaValidaRefrescada = $tareaValida->fresh();
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tareaValidaRefrescada->estado);
        $this->assertEquals(1, $socioValido->fresh()->firma);
    }

    /**
     * Requirement 3: Pre-billing Charge Suppression
     * A socio scheduled for BAJA_TEMPORAL_SOCIO right before monthly billing
     * must be set to CAN and NOT charged when CargosController::cargarMensualidades runs.
     * Meanwhile, an active control socio must receive their regular monthly charges.
     */
    public function test_pre_billing_charge_suppression_prevents_charges_for_deactivated_socio(): void
    {
        // 1. Socio que será dado de baja
        $socioBaja = $this->createSocio(['nombre' => 'Candidato', 'apellido_p' => 'BajaPreFacturacion']);
        SocioMembresia::create([
            'id_socio' => $socioBaja->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);
        $cuota1 = Cuota::firstOrCreate(['descripcion' => 'Cuota Mensual M3 Test A'], ['monto' => 1750.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socioBaja->id, 'id_cuota' => $cuota1->id]);

        // 2. Socio de control activo que SÍ debe ser cobrado
        $socioControl = $this->createSocio(['nombre' => 'Control', 'apellido_p' => 'SigueActivo']);
        SocioMembresia::create([
            'id_socio' => $socioControl->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);
        SocioCuota::create(['id_socio' => $socioControl->id, 'id_cuota' => $cuota1->id]);

        // 3. Programar la baja pre-facturación
        $tareaBaja = $this->service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socioBaja->id, 'motivo' => 'Baja agendada antes de corte'],
        ], $this->userSistemas->id);

        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaBaja->estado);

        // 4. Ejecutar el proceso oficial de facturación mensual vía CargosController
        $controller = app(CargosController::class);
        $request = new Request(['fecha' => now()->toDateString()]);
        $controller->cargarMensualidades($request);

        // 5. Verificaciones
        // La tarea debe haber pasado a EJECUTADA automáticamente por el hook
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tareaBaja->fresh()->estado);

        // La membresía del socio debe estar en 'CAN'
        $this->assertEquals('CAN', $socioBaja->fresh()->socioMembresia->estado);

        // El socio dado de baja NO debe tener cargos en estado_cuenta para este mes
        $cargosSocioBaja = EstadoCuenta::where('id_socio', $socioBaja->id)
            ->whereMonth('fecha', now()->month)
            ->whereYear('fecha', now()->year)
            ->count();
        $this->assertEquals(0, $cargosSocioBaja, 'El socio dado de baja no debe recibir cobros mensuales');

        // El socio control SÍ debe tener su cargo mensual aplicado
        $cargosSocioControl = EstadoCuenta::where('id_socio', $socioControl->id)
            ->whereMonth('fecha', now()->month)
            ->whereYear('fecha', now()->year)
            ->count();
        $this->assertEquals(1, $cargosSocioControl, 'El socio activo de control debe recibir su cargo mensual normal');
    }

    /**
     * Requirement 4: Audit Provenance Isolation
     * Automated executions must persistently record origen = 'PROGRAMADO' and departamento = 'SISTEMAS',
     * even when the system is executing in the context of an authenticated non-Sistemas user (e.g. Recepcion).
     */
    public function test_audit_provenance_preserves_programado_and_sistemas_under_authenticated_session(): void
    {
        // Forzar sesión activa como usuario de Recepción
        $this->actingAs($this->userRecepcion);

        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->userRecepcion->id);

        // Ejecución sincrónica de la tarea
        $this->service->ejecutarTarea($tarea);

        // Inspeccionar el registro en movimientos_auditoria
        $auditoria = MovimientoAuditoria::where('entidad_tipo', 'Socio')
            ->where('entidad_id', $socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditoria, 'Debe existir un registro de auditoría');
        $this->assertEquals('PROGRAMADO', $auditoria->origen, 'El origen debe ser estricta e inmutablemente PROGRAMADO');
        $this->assertEquals(MovimientoAuditoria::DEPTO_SISTEMAS, $auditoria->departamento, 'El departamento debe ser estricta e inmutablemente SIS');

        // Verificar que tras la ejecución automática, el contexto del usuario autenticado no fue corrompido
        // Si el usuario de recepción hace una operación manual subsecuente, esta debe ser MANUAL / REC
        $auditoriaService = app(AuditoriaService::class);
        $movManual = $auditoriaService->registrarMovimiento(
            MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            'Socio',
            $socio->id,
            $socio->id
        );
        $this->assertEquals('MANUAL', $movManual->origen, 'Operaciones posteriores del usuario autenticado deben volver a origen MANUAL');
        $this->assertEquals('REC', $movManual->departamento, 'Operaciones posteriores deben reflejar el departamento del usuario autenticado');
    }
}
