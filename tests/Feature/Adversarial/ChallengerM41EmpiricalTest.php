<?php

namespace Tests\Feature\Adversarial;

use App\Livewire\Sistemas\Recepcion\ListaSocios;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class ChallengerM41EmpiricalTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;
    protected User $userRecepcion;
    protected User $userAlmacen;
    protected User $userCocina;
    protected User $userAdministracion;
    protected User $userSinPermisos;

    protected function setUp(): void
    {
        parent::setUp();

        // 1. Usuario Sistemas ('SIS')
        $this->userSistemas = User::factory()->create([
            'name' => 'Sistemas Challenger',
            'email' => 'sis.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        // 2. Usuario Recepción ('RECEP')
        $this->userRecepcion = User::factory()->create([
            'name' => 'Recepcion Challenger',
            'email' => 'recep.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userRecepcion->id,
            'clave_departamento' => 'RECEP',
        ]);

        // 3. Usuario Almacén ('ALM')
        $this->userAlmacen = User::factory()->create([
            'name' => 'Almacen Challenger',
            'email' => 'alm.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userAlmacen->id,
            'clave_departamento' => 'ALM',
        ]);

        // 4. Usuario Cocina ('COC')
        $this->userCocina = User::factory()->create([
            'name' => 'Cocina Challenger',
            'email' => 'coc.' . uniqid() . '@test.com',
        ]);
        UserPermisos::create([
            'id_user' => $this->userCocina->id,
            'clave_departamento' => 'COC',
        ]);

        // 5. Usuario Administración ('ADM')
        $this->userAdministracion = User::factory()->create([
            'name' => 'Admin Challenger',
            'email' => 'adm.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user' => $this->userAdministracion->id,
            'clave_departamento' => 'ADM',
        ]);

        // 6. Usuario sin permisos
        $this->userSinPermisos = User::factory()->create([
            'name' => 'Sin Permisos Challenger',
            'email' => 'noperm.' . uniqid() . '@vistaverde.test',
        ]);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Test',
            'apellido_p' => 'Challenger',
            'apellido_m' => 'Empirical',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // 1. DEPARTMENT BOUNDARY ADVERSARIAL CHALLENGES
    // =========================================================================

    /**
     * Requirement 1: Department boundary challenge for /sistemas/recepcion/tareas-programadas
     * Verify all non-Sistemas departments are blocked and redirected to route('home') with error_permisos.
     */
    public function test_department_boundary_tareas_programadas_blocks_all_non_sistemas_users(): void
    {
        $nonSistemasUsers = [
            'Recepción'      => $this->userRecepcion,
            'Almacén'        => $this->userAlmacen,
            'Cocina'         => $this->userCocina,
            'Administración' => $this->userAdministracion,
            'Sin Permisos'   => $this->userSinPermisos,
        ];

        foreach ($nonSistemasUsers as $deptName => $user) {
            $response = $this->actingAs($user)->get('/sistemas/recepcion/tareas-programadas');
            $response->assertStatus(302);
            $response->assertRedirect(route('home'));
            $response->assertSessionHas('error_permisos', 'No tienes permisos para sistemas');
        }

        // Guest access must be redirected to /login
        $this->app['auth']->logout();
        $guestResponse = $this->get('/sistemas/recepcion/tareas-programadas');
        $guestResponse->assertStatus(302);
        $guestResponse->assertRedirect('/login');

        // Sistemas authorized user gets 200 OK
        $sisResponse = $this->actingAs($this->userSistemas)->get('/sistemas/recepcion/tareas-programadas');
        $sisResponse->assertStatus(200);
    }

    /**
     * Requirement 1: Department boundary challenge for /sistemas/recepcion
     * Verify all non-Sistemas departments are blocked and redirected to route('home') with error_permisos.
     */
    public function test_department_boundary_sistemas_recepcion_blocks_all_non_sistemas_users(): void
    {
        $nonSistemasUsers = [
            'Recepción'      => $this->userRecepcion,
            'Almacén'        => $this->userAlmacen,
            'Cocina'         => $this->userCocina,
            'Administración' => $this->userAdministracion,
            'Sin Permisos'   => $this->userSinPermisos,
        ];

        foreach ($nonSistemasUsers as $deptName => $user) {
            $response = $this->actingAs($user)->get('/sistemas/recepcion');
            $response->assertStatus(302);
            $response->assertRedirect(route('home'));
            $response->assertSessionHas('error_permisos', 'No tienes permisos para sistemas');
        }

        // Guest access must be redirected to /login
        $this->app['auth']->logout();
        $guestResponse = $this->get('/sistemas/recepcion');
        $guestResponse->assertStatus(302);
        $guestResponse->assertRedirect('/login');

        // Sistemas authorized user gets 200 OK
        $sisResponse = $this->actingAs($this->userSistemas)->get('/sistemas/recepcion');
        $sisResponse->assertStatus(200);
    }

    // =========================================================================
    // 2. SIGNATURE TOGGLE EMPIRICAL & AUDIT INTEGRITY CHALLENGES
    // =========================================================================

    /**
     * Requirement 2: Signature toggle challenge - ACTIVACION_FIRMA
     * Verify toggleFirma genuinely toggles socios.firma and generates genuine audit record:
     * - tipo_movimiento = 'ACTIVACION_FIRMA'
     * - departamento = 'SIS'
     * - origen = 'MANUAL'
     */
    public function test_signature_toggle_activation_persists_in_db_and_generates_sis_manual_audit(): void
    {
        $socio = $this->createSocio(['firma' => 0]);
        $this->assertEquals(0, $socio->fresh()->firma);

        $initialAuditCount = MovimientoAuditoria::where('id_socio', $socio->id)->count();

        // Call toggleFirma via ListaSocios component as Sistemas operator
        $component = Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', $socio->id);

        $component->assertSee("Firma habilitada exitosamente para el socio #{$socio->id}.");

        // 1. Verify DB mutation
        $socio->refresh();
        $this->assertSame(1, (int)$socio->firma, 'El campo socios.firma debe ser exactamente 1 en la base de datos.');

        // 2. Verify audit record in movimientos_auditoria
        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit, 'Debe existir un registro de auditoría en movimientos_auditoria.');
        $this->assertSame('ACTIVACION_FIRMA', $audit->tipo_movimiento);
        $this->assertSame('Socio', $audit->entidad_tipo);
        $this->assertSame((string)$socio->id, (string)$audit->entidad_id);
        $this->assertSame($socio->id, $audit->id_socio);
        $this->assertSame('SIS', $audit->departamento, "El departamento debe ser 'SIS'.");
        $this->assertSame('MANUAL', $audit->origen, "El origen debe ser 'MANUAL'.");
        $this->assertSame($this->userSistemas->id, $audit->id_usuario);
        $this->assertSame($this->userSistemas->name, $audit->usuario_nombre);
        $this->assertSame(0, $audit->datos_anteriores['firma'] ?? null);
        $this->assertSame(1, $audit->datos_nuevos['firma'] ?? null);
        $this->assertEquals($initialAuditCount + 1, MovimientoAuditoria::where('id_socio', $socio->id)->count());
    }

    /**
     * Requirement 2: Signature toggle challenge - DESACTIVACION_FIRMA
     * Verify toggleFirma genuinely deactivates socios.firma and generates genuine audit record:
     * - tipo_movimiento = 'DESACTIVACION_FIRMA'
     * - departamento = 'SIS'
     * - origen = 'MANUAL'
     */
    public function test_signature_toggle_deactivation_persists_in_db_and_generates_sis_manual_audit(): void
    {
        $socio = $this->createSocio(['firma' => 1]);
        $this->assertEquals(1, $socio->fresh()->firma);

        $initialAuditCount = MovimientoAuditoria::where('id_socio', $socio->id)->count();

        // Call toggleFirma via ListaSocios component as Sistemas operator
        $component = Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', $socio->id);

        $component->assertSee("Firma deshabilitada exitosamente para el socio #{$socio->id}.");

        // 1. Verify DB mutation
        $socio->refresh();
        $this->assertSame(0, (int)$socio->firma, 'El campo socios.firma debe ser exactamente 0 en la base de datos.');

        // 2. Verify audit record in movimientos_auditoria
        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit, 'Debe existir un registro de auditoría en movimientos_auditoria.');
        $this->assertSame('DESACTIVACION_FIRMA', $audit->tipo_movimiento);
        $this->assertSame('Socio', $audit->entidad_tipo);
        $this->assertSame((string)$socio->id, (string)$audit->entidad_id);
        $this->assertSame($socio->id, $audit->id_socio);
        $this->assertSame('SIS', $audit->departamento, "El departamento debe ser 'SIS'.");
        $this->assertSame('MANUAL', $audit->origen, "El origen debe ser 'MANUAL'.");
        $this->assertSame($this->userSistemas->id, $audit->id_usuario);
        $this->assertSame($this->userSistemas->name, $audit->usuario_nombre);
        $this->assertSame(1, $audit->datos_anteriores['firma'] ?? null);
        $this->assertSame(0, $audit->datos_nuevos['firma'] ?? null);
        $this->assertEquals($initialAuditCount + 1, MovimientoAuditoria::where('id_socio', $socio->id)->count());
    }

    /**
     * Requirement 2: Multi-cycle rapid toggle consistency stress test
     */
    public function test_rapid_consecutive_toggle_cycles_maintain_strict_audit_and_state_consistency(): void
    {
        $socio = $this->createSocio(['firma' => 0]);
        $component = Livewire::actingAs($this->userSistemas)->test(ListaSocios::class);

        // Sequence: 0 -> 1 -> 0 -> 1 -> 0
        $expectedStates = [1, 0, 1, 0];
        $expectedTypes = [
            'ACTIVACION_FIRMA',
            'DESACTIVACION_FIRMA',
            'ACTIVACION_FIRMA',
            'DESACTIVACION_FIRMA',
        ];

        foreach ($expectedStates as $index => $expectedFirma) {
            $component->call('toggleFirma', $socio->id);
            $this->assertSame($expectedFirma, (int)$socio->fresh()->firma);
        }

        $audits = MovimientoAuditoria::where('id_socio', $socio->id)
            ->orderBy('id', 'asc')
            ->get();

        $this->assertCount(4, $audits);
        foreach ($audits as $idx => $audit) {
            $this->assertSame($expectedTypes[$idx], $audit->tipo_movimiento);
            $this->assertSame('SIS', $audit->departamento);
            $this->assertSame('MANUAL', $audit->origen);
            $this->assertSame($this->userSistemas->id, $audit->id_usuario);
        }
    }

    /**
     * Edge case: Toggle on non-existent socio throws exception without writing corrupt audit records
     */
    public function test_toggle_firma_for_non_existent_socio_fails_safely(): void
    {
        $initialAuditCount = MovimientoAuditoria::count();

        $this->expectException(ModelNotFoundException::class);

        Livewire::actingAs($this->userSistemas)
            ->test(ListaSocios::class)
            ->call('toggleFirma', 999999999);

        $this->assertSame($initialAuditCount, MovimientoAuditoria::count());
    }

    // =========================================================================
    // 3. SCHEDULED TASKS LIVEWIRE INTERFACE INTEGRITY
    // =========================================================================

    /**
     * Verify scheduling and cancellation of tasks via Livewire TareasProgramadas
     */
    public function test_sistemas_tareas_programadas_livewire_can_schedule_and_cancel_task(): void
    {
        $socio = $this->createSocio();
        $fechaFutura = now()->addDays(2)->format('Y-m-d\TH:i');

        // 1. Programar tarea fuera de ciclo desde componente Livewire
        $component = Livewire::actingAs($this->userSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_FUERA_CICLO)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
            ->set('fecha_programada', $fechaFutura)
            ->set('id_socio', $socio->id)
            ->set('habilitar_firma', true)
            ->call('programarTarea')
            ->assertHasNoErrors();

        $tarea = TareaProgramada::where('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
            ->where('payload->id_socio', $socio->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($tarea);
        $this->assertSame(TareaProgramada::ESTADO_PENDIENTE, $tarea->estado);
        $this->assertSame(TareaProgramada::MOMENTO_FUERA_CICLO, $tarea->momento_ejecucion);
        $this->assertSame($this->userSistemas->id, $tarea->id_usuario_creador);
        $this->assertTrue((bool)$tarea->payload['habilitar']);

        // 2. Cancelar la tarea desde componente Livewire
        $component->call('cancelarTarea', $tarea->id);

        $this->assertSame(TareaProgramada::ESTADO_CANCELADA, $tarea->fresh()->estado);
    }
}
