<?php

namespace Tests\Feature\Console;

use App\Http\Controllers\CargosController;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Tests\TestCase;

class TareasProgramadasExecutionTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['name' => 'Admin Scheduler']);
        UserPermisos::create(['id_user' => $this->user->id, 'clave_departamento' => 'SIS']);
        $this->actingAs($this->user);
    }

    /**
     * Verifica que el comando tareas:procesar está registrado y corre exitosamente.
     */
    public function test_comando_tareas_procesar_ejecuta_correctamente(): void
    {
        $this->artisan('tareas:procesar')
            ->expectsOutputToContain('Procesamiento completado con éxito')
            ->assertSuccessful();
    }

    /**
     * Verifica que el scheduler de Kernel registra tareas:procesar cada minuto sin solapamiento.
     */
    public function test_scheduler_registra_tareas_procesar_cada_minuto_sin_solapamiento(): void
    {
        $schedule = app(Schedule::class);
        $events = collect($schedule->events());

        $event = $events->first(function ($e) {
            return str_contains($e->command, 'tareas:procesar');
        });

        $this->assertNotNull($event, 'El comando tareas:procesar debe estar registrado en el Scheduler.');
        $this->assertEquals('* * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }

    /**
     * Verifica que CargosController ejecuta el hook pre-facturación automáticamente.
     */
    public function test_cargar_mensualidades_invoca_hook_pre_facturacion_automaticamente(): void
    {
        $socio = Socio::create([
            'nombre' => 'TestHook',
            'apellido_p' => 'Scheduler',
            'apellido_m' => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'hook.' . uniqid() . '@test.com',
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Hook IND'], ['monto' => 1200.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        $tarea = TareaProgramada::create([
            'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
            'momento_ejecucion' => 'PRE_FACTURACION',
            'fecha_programada' => now(),
            'payload' => ['id_socio' => $socio->id],
            'estado' => 'PENDIENTE',
            'id_usuario_creador' => $this->user->id,
        ]);

        $controller = app(CargosController::class);
        $controller->cargarMensualidades(new Request(['fecha' => now()->toDateString()]));

        $this->assertEquals('EJECUTADA', $tarea->fresh()->estado);
        $this->assertEquals('CAN', $socio->fresh()->socioMembresia->estado);

        $cargos = EstadoCuenta::where('id_socio', $socio->id)
            ->whereMonth('fecha', now()->month)
            ->whereYear('fecha', now()->year)
            ->count();

        $this->assertEquals(0, $cargos);
    }
}
