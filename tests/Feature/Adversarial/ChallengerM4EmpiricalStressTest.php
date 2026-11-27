<?php

namespace Tests\Feature\Adversarial;

use App\Livewire\Sistemas\Recepcion\ListaSocios;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\Cuota;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class ChallengerM4EmpiricalStressTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;
    protected User $userRecepcion;
    protected Socio $socio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSistemas = User::factory()->create([
            'name'  => 'Sistemas Challenger',
            'email' => 'sistemas.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->userRecepcion = User::factory()->create([
            'name'  => 'Recepcion Operador',
            'email' => 'recepcion.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->userRecepcion->id,
            'clave_departamento' => 'RECEP',
        ]);

        $this->socio = Socio::create([
            'nombre'         => 'Adversarial',
            'apellido_p'     => 'Socio',
            'apellido_m'     => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'socio.' . uniqid() . '@test.com',
            'firma'          => 0,
        ]);
    }

    // =========================================================================
    // 1. LIVEWIRE TAREAS PROGRAMADAS - SCHEDULING WITH AUTH ATTRIBUTION
    // =========================================================================

    /**
     * Empirical Challenge 1A: Programar tarea válida pre-facturación persiste en BD
     * con id_usuario_creador = auth()->id(), estado PENDIENTE y payload correcto.
     */
    public function test_scheduling_pre_facturacion_task_persists_with_creator_attribution(): void
    {
        $this->actingAs($this->userSistemas);

        $initialCount = TareaProgramada::count();

        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $this->socio->id)
            ->set('motivo', 'Baja temporal agendada por Challenger M4')
            ->call('programar')
            ->assertHasNoErrors()
            ->assertSee('programada exitosamente');

        $this->assertEquals($initialCount + 1, TareaProgramada::count());

        $tarea = TareaProgramada::latest('id')->first();
        $this->assertNotNull($tarea);
        $this->assertEquals(TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO, $tarea->tipo_tarea);
        $this->assertEquals(TareaProgramada::MOMENTO_PRE_FACTURACION, $tarea->momento_ejecucion);
        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tarea->estado);
        $this->assertEquals($this->userSistemas->id, $tarea->id_usuario_creador);
        $this->assertEquals(now()->startOfMonth()->toDateString(), $tarea->fecha_programada?->toDateString());
        $this->assertEquals($this->socio->id, $tarea->payload['id_socio']);
        $this->assertStringContainsString('Baja temporal', $tarea->payload['motivo']);
        $this->assertStringContainsString($this->userSistemas->name, $tarea->payload['actor']);
    }

    /**
     * Empirical Challenge 1B: Programar tarea fuera de ciclo persiste con fecha programada futura.
     */
    public function test_scheduling_fuera_de_ciclo_task_persists_with_future_date(): void
    {
        $this->actingAs($this->userSistemas);

        $fechaFutura = now()->addDays(3)->format('Y-m-d\TH:i');

        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
            ->set('id_socio', $this->socio->id)
            ->set('habilitar_firma', true)
            ->set('fecha_programada', $fechaFutura)
            ->call('programar')
            ->assertHasNoErrors()
            ->assertSee('programada exitosamente');

        $tarea = TareaProgramada::where('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
            ->latest('id')
            ->first();

        $this->assertNotNull($tarea);
        $this->assertEquals(TareaProgramada::MOMENTO_FUERA_CICLO, $tarea->momento_ejecucion);
        $this->assertEquals($this->userSistemas->id, $tarea->id_usuario_creador);
        $this->assertTrue((bool)$tarea->payload['habilitar']);
        $this->assertEquals($this->socio->id, $tarea->payload['id_socio']);
    }

    // =========================================================================
    // 2. LIVEWIRE CANCEL ACTION - LIFECYCLE TRANSITIONS
    // =========================================================================

    /**
     * Empirical Challenge 2A: Llamar a cancelar(id) transiciona tarea PENDIENTE a CANCELADA.
     */
    public function test_cancel_action_transitions_pendiente_task_to_cancelada(): void
    {
        $this->actingAs($this->userSistemas);

        $tarea = TareaProgramada::create([
            'tipo_tarea'         => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion'  => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'            => ['id_socio' => $this->socio->id, 'motivo' => 'Test cancelacion'],
            'estado'             => TareaProgramada::ESTADO_PENDIENTE,
            'intentos'           => 0,
            'id_usuario_creador' => $this->userSistemas->id,
        ]);

        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tarea->estado);

        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->call('cancelar', $tarea->id)
            ->assertSee('cancelada correctamente');

        $tarea->refresh();
        $this->assertEquals(TareaProgramada::ESTADO_CANCELADA, $tarea->estado);
        $this->assertArrayHasKey('motivo_cancelacion', $tarea->resultado ?? []);
        $this->assertStringContainsString('Cancelada', $tarea->resultado['motivo_cancelacion']);
    }

    /**
     * Empirical Challenge 2B: Cancelar tarea ya EJECUTADA es rechazado con error en sesión.
     */
    public function test_canceling_already_executed_task_is_rejected(): void
    {
        $this->actingAs($this->userSistemas);

        $tarea = TareaProgramada::create([
            'tipo_tarea'         => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion'  => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'payload'            => ['id_socio' => $this->socio->id],
            'estado'             => TareaProgramada::ESTADO_EJECUTADA,
            'intentos'           => 1,
            'id_usuario_creador' => $this->userSistemas->id,
        ]);

        Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->call('cancelar', $tarea->id)
            ->assertSee('Error al cancelar tarea');

        $tarea->refresh();
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->estado);
    }

    // =========================================================================
    // 3. VALIDATION STRESS - DEFENSE AGAINST INVALID PAYLOADS
    // =========================================================================

    /**
     * Empirical Challenge 3A: Payload sin id_socio requerido falla validación y no persiste.
     */
    public function test_validation_stress_missing_socio_id_fails(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', null)
            ->call('programar')
            ->assertHasErrors(['id_socio']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    /**
     * Empirical Challenge 3B: Tarea fuera de ciclo sin fecha programada falla validación.
     */
    public function test_validation_stress_missing_scheduled_date_for_fuera_de_ciclo(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
            ->set('id_socio', $this->socio->id)
            ->set('fecha_programada', null)
            ->call('programar')
            ->assertHasErrors(['fecha_programada']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    /**
     * Empirical Challenge 3C: Monto negativo en actualización de cuota es rechazado por min:0.
     */
    public function test_validation_stress_negative_amount_is_rejected(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        $cuota = Cuota::firstOrCreate(
            ['descripcion' => 'Cuota Adversarial Test'],
            ['monto' => 1500.00, 'tipo' => 'FIJA']
        );

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA)
            ->set('id_cuota', $cuota->id)
            ->set('nuevo_monto', -250.50)
            ->set('fecha_programada', now()->addDay()->format('Y-m-d\TH:i'))
            ->call('programar')
            ->assertHasErrors(['nuevo_monto']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    /**
     * Empirical Challenge 3D: Momento de ejecución inválido es rechazado por Rule::in.
     */
    public function test_validation_stress_invalid_moment_is_rejected(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', 'MOMENTO_INEXISTENTE_HACK')
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $this->socio->id)
            ->call('programar')
            ->assertHasErrors(['momento_ejecucion']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    /**
     * Empirical Challenge 3E: Cambio de membresía con clave anterior idéntica a nueva es rechazado.
     */
    public function test_validation_stress_identical_membership_keys_rejected(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_MEMBRESIA)
            ->set('id_socio', $this->socio->id)
            ->set('clave_anterior', 'IND')
            ->set('nueva_clave', 'IND')
            ->call('programar')
            ->assertHasErrors(['nueva_clave']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    /**
     * Empirical Challenge 3F: Posición de texto inválida en cuota personalizada es rechazada.
     */
    public function test_validation_stress_invalid_text_position_rejected(): void
    {
        $this->actingAs($this->userSistemas);
        $initialCount = TareaProgramada::count();

        Livewire::test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA)
            ->set('id_socio_cuota', 99)
            ->set('nuevo_monto', 500.0)
            ->set('posicion_texto', 'centro_invalido')
            ->set('fecha_programada', now()->addDay()->format('Y-m-d\TH:i'))
            ->call('programar')
            ->assertHasErrors(['posicion_texto']);

        $this->assertEquals($initialCount, TareaProgramada::count());
    }

    // =========================================================================
    // 4. SIGNATURE TOGGLE INTEGRITY & AUDIT TRAIL (R4 & R1)
    // =========================================================================

    /**
     * Empirical Challenge 4A: Alternancia de firma desde ListaSocios persiste y genera auditoría R1.
     */
    public function test_toggle_firma_persists_and_creates_audit_record(): void
    {
        $this->actingAs($this->userSistemas);
        $this->assertEquals(0, $this->socio->firma);

        // Habilitar firma
        Livewire::test(ListaSocios::class)
            ->call('toggleFirma', $this->socio->id);

        $this->assertEquals(1, $this->socio->fresh()->firma);

        $auditoriaAct = MovimientoAuditoria::where('tipo_movimiento', 'ACTIVACION_FIRMA')
            ->where('id_socio', $this->socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditoriaAct);
        $this->assertEquals('MANUAL', $auditoriaAct->origen);
        $this->assertEquals('SIS', $auditoriaAct->departamento);

        // Deshabilitar firma
        Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', $this->socio->id);

        $this->assertEquals(0, $this->socio->fresh()->firma);

        $auditoriaDesact = MovimientoAuditoria::where('tipo_movimiento', 'DESACTIVACION_FIRMA')
            ->where('id_socio', $this->socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditoriaDesact);
        $this->assertEquals('MANUAL', $auditoriaDesact->origen);
        $this->assertEquals('SIS', $auditoriaDesact->departamento);
    }
}
