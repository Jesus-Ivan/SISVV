<?php

namespace Tests\Feature\Adversarial;

use App\Models\Cuota;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\TareaProgramadaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class Milestone3AdversarialTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;
    protected TareaProgramadaService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Adversarial Tester']);
        UserPermisos::create(['id_user' => $this->user->id, 'clave_departamento' => 'SIS']);
        $this->actingAs($this->user);

        $this->service = app(TareaProgramadaService::class);
    }

    protected function createTestSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Test',
            'apellido_p' => 'Adversarial',
            'apellido_m' => 'M3',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'adv.' . uniqid() . '@vistaverde.com',
            'firma' => 0,
        ], $overrides));
    }

    /**
     * Test 1: Boundary Outside-cycle vs Pre-billing:
     * - Outside-cycle tasks scheduled in the future remain PENDIENTE.
     * - Outside-cycle tasks scheduled in the past/now are executed.
     * - Pre-billing tasks are NOT executed by procesarTareasPendientesFueraDeCiclo(), even if their date is past/now.
     * - Pre-billing tasks are executed ONLY when ejecutarTareasPreFacturacion() is invoked.
     * - Future-dated pre-billing tasks beyond the cutoff remain PENDIENTE.
     */
    public function test_boundary_outside_cycle_vs_pre_billing_execution(): void
    {
        $socioFueraCicloFutura = $this->createTestSocio(['firma' => 0]);
        $socioFueraCicloPasada = $this->createTestSocio(['firma' => 0]);
        $socioPreFacturacionPasada = $this->createTestSocio();
        $socioPreFacturacionFutura = $this->createTestSocio();

        SocioMembresia::create(['id_socio' => $socioPreFacturacionPasada->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socioPreFacturacionFutura->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        // 1. Tarea fuera de ciclo a futuro (+2 horas)
        $tareaFueraCicloFutura = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->addHours(2),
            'payload' => ['id_socio' => $socioFueraCicloFutura->id, 'habilitar' => true],
        ], $this->user->id);

        // 2. Tarea fuera de ciclo en el pasado (-5 minutos)
        $tareaFueraCicloPasada = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now()->subMinutes(5),
            'payload' => ['id_socio' => $socioFueraCicloPasada->id, 'habilitar' => true],
        ], $this->user->id);

        // 3. Tarea pre-facturación con fecha actual/pasada
        $tareaPreFacturacionPasada = $this->service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now()->subMinutes(10),
            'payload' => ['id_socio' => $socioPreFacturacionPasada->id],
        ], $this->user->id);

        // 4. Tarea pre-facturación a futuro lejano (próximo mes)
        $tareaPreFacturacionFutura = $this->service->programarTarea([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now()->addMonths(2),
            'payload' => ['id_socio' => $socioPreFacturacionFutura->id],
        ], $this->user->id);

        // FASE 1: Ejecutar runner fuera de ciclo
        $ejecutadasFueraCiclo = $this->service->procesarTareasPendientesFueraDeCiclo();

        // Verificaciones FASE 1:
        // Solo la tarea fuera de ciclo pasada debió ejecutarse
        $this->assertEquals(1, $ejecutadasFueraCiclo, 'Solo debe ejecutarse 1 tarea fuera de ciclo vencida');
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tareaFueraCicloPasada->fresh()->estado);
        $this->assertEquals(1, $socioFueraCicloPasada->fresh()->firma);

        // Tarea fuera de ciclo futura DEBE permanecer PENDIENTE
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaFueraCicloFutura->fresh()->estado);
        $this->assertEquals(0, $socioFueraCicloFutura->fresh()->firma);

        // Tarea pre-facturación NUNCA debe ejecutarse con el runner fuera de ciclo
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaPreFacturacionPasada->fresh()->estado, 'Las tareas pre-facturación NO deben ejecutarse con procesarTareasPendientesFueraDeCiclo');
        $this->assertEquals('MEN', $socioPreFacturacionPasada->fresh()->socioMembresia->estado);

        // Tarea pre-facturación futura DEBE permanecer PENDIENTE
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaPreFacturacionFutura->fresh()->estado);

        // FASE 2: Ejecutar hook pre-facturación para el período actual
        $ejecutadasPreFacturacion = $this->service->ejecutarTareasPreFacturacion(now()->format('Y-m'), now()->endOfDay());

        // Verificaciones FASE 2:
        // La tarea pre-facturación pasada debe ejecutarse ahora
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tareaPreFacturacionPasada->fresh()->estado);
        $this->assertEquals('CAN', $socioPreFacturacionPasada->fresh()->socioMembresia->estado);

        // La tarea pre-facturación del próximo mes DEBE permanecer PENDIENTE
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaPreFacturacionFutura->fresh()->estado, 'Tareas pre-facturación de meses futuros no deben ejecutarse');
        $this->assertEquals('MEN', $socioPreFacturacionFutura->fresh()->socioMembresia->estado);

        // La tarea fuera de ciclo futura DEBE seguir PENDIENTE
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tareaFueraCicloFutura->fresh()->estado);
    }

    /**
     * Test 2: Double dispatch & concurrency check:
     * Verify whether task state transitions use locking or atomic checks
     * so two workers cannot execute the same task twice concurrently.
     *
     * HARDENED WITH ATOMIC CAS GUARD:
     * In TareaProgramadaService::ejecutarTarea(), atomic Compare-And-Swap prevents
     * Worker 2 from executing a task that is already EN_PROCESO, preserving intentos = 1.
     */
    public function test_concurrent_double_dispatch_guard_empirical_behavior(): void
    {
        $socio = $this->createTestSocio(['firma' => 0]);

        $tarea = $this->service->programarTarea([
            'tipo_tarea' => 'CAMBIO_ESTADO_FIRMA',
            'momento_ejecucion' => 'FUERA_CICLO',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->user->id);

        // Worker 1 toma la tarea y la marca EN_PROCESO
        $tarea->marcarEnProceso();
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tarea->fresh()->estado);
        $this->assertEquals(1, $tarea->fresh()->intentos);

        // Worker 2 recibe la misma tarea simultáneamente (double dispatch o worker concurrente)
        $this->service->ejecutarTarea($tarea);

        // Con el CAS guard activo: Worker 2 omite la ejecución al no estar PENDIENTE
        $tareaActualizada = $tarea->fresh();
        $this->assertEquals(1, $tareaActualizada->intentos, 'Worker 2 omitió ejecución atómicamente vía CAS guard');
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tareaActualizada->estado);
        $this->assertEquals(0, $socio->fresh()->firma, 'Worker 2 no re-ejecutó la acción de dominio');
    }
}
