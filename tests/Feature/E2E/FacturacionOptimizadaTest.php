<?php

namespace Tests\Feature\E2E;

use App\Events\FacturacionProgresoEvent;
use App\Http\Controllers\CargosController;
use App\Jobs\ProcesarFacturacionMensualJob;
use App\Livewire\Sistemas\Recepcion\CargarMensualidades;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\FacturacionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class FacturacionOptimizadaTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['name' => 'Admin Facturación']);
        UserPermisos::create(['id_user' => $this->user->id, 'clave_departamento' => 'SIS']);
        $this->actingAs($this->user);
    }

    /**
     * Verifica que una petición con flag async o formato JSON despache el Job a la cola 'sistemas'.
     */
    public function test_cargar_mensualidades_despacha_job_a_cola_sistemas_en_modo_asincrono(): void
    {
        Queue::fake();

        $controller = app(CargosController::class);
        $request = new Request(['fecha' => '2026-11-01', 'async' => 1]);

        $response = $controller->cargarMensualidades($request);

        Queue::assertPushedOn('sistemas', ProcesarFacturacionMensualJob::class, function ($job) {
            return $job->fechaString === '2026-11-01' && $job->queue === 'sistemas';
        });

        $this->assertEquals('queued', $response->getData()->status);
        $this->assertEquals('sistemas', $response->getData()->queue);
    }

    /**
     * Verifica que FacturacionService ejecuta la facturación por bloques y es idempotente.
     */
    public function test_facturacion_service_genera_cargos_y_mantiene_idempotencia(): void
    {
        $socio = Socio::create([
            'nombre' => 'Juan',
            'apellido_p' => 'Facturacion',
            'apellido_m' => 'Test',
            'fecha_registro' => '2026-01-01',
            'correo1' => 'fact.' . uniqid() . '@test.com',
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Mensual Test'], ['monto' => 1500.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        $service = app(FacturacionService::class);
        $fecha = '2026-11-01';

        // Primera corrida
        $resultado1 = $service->facturar(fecha: $fecha, chunkSize: 10, chunkPauseMicroseconds: 0);

        $this->assertTrue($resultado1['success']);
        $cargos = EstadoCuenta::where('id_socio', $socio->id)
            ->where('fecha', $fecha)
            ->where('id_cuota', $cuota->id)
            ->count();
        $this->assertEquals(1, $cargos);

        // Segunda corrida (debe ser idempotente, no duplicar)
        $resultado2 = $service->facturar(fecha: $fecha, chunkSize: 10, chunkPauseMicroseconds: 0);
        $this->assertTrue($resultado2['success']);

        $cargosDespues = EstadoCuenta::where('id_socio', $socio->id)
            ->where('fecha', $fecha)
            ->where('id_cuota', $cuota->id)
            ->count();
        $this->assertEquals(1, $cargosDespues);
    }

    /**
     * Verifica que ProcesarFacturacionMensualJob emite eventos de progreso y actualiza caché.
     */
    public function test_job_emite_eventos_de_progreso_y_actualiza_cache(): void
    {
        Event::fake([FacturacionProgresoEvent::class]);

        $socio = Socio::create([
            'nombre' => 'Pedro',
            'apellido_p' => 'JobTest',
            'apellido_m' => 'Prueba',
            'fecha_registro' => '2026-01-01',
            'correo1' => 'job.' . uniqid() . '@test.com',
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Job Test'], ['monto' => 800.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        $job = new ProcesarFacturacionMensualJob('2026-11-01', $this->user->id);
        $job->handle(app(FacturacionService::class));

        // Eventos transmitidos
        Event::assertDispatched(FacturacionProgresoEvent::class, function ($event) {
            return $event->estado === 'iniciando';
        });

        Event::assertDispatched(FacturacionProgresoEvent::class, function ($event) {
            return $event->estado === 'completado' && $event->porcentaje == 100.0;
        });

        // Caché persistido
        $estadoCache = Cache::get(ProcesarFacturacionMensualJob::CACHE_KEY);
        $this->assertNotNull($estadoCache);
        $this->assertEquals('completado', $estadoCache['estado']);
        $this->assertEquals(100.0, $estadoCache['porcentaje']);
    }

    /**
     * Verifica el componente Livewire CargarMensualidades.
     */
    public function test_componente_livewire_inicia_facturacion_y_reacciona_a_eventos(): void
    {
        Queue::fake();

        Livewire::test(CargarMensualidades::class)
            ->set('fecha', '2026-11-01')
            ->call('iniciarFacturacion')
            ->assertSet('procesando', true)
            ->assertSet('estado', 'iniciando');

        Queue::assertPushedOn('sistemas', ProcesarFacturacionMensualJob::class);

        // Simular recepción de evento WebSocket
        Livewire::test(CargarMensualidades::class)
            ->dispatch('echo:facturacion-mensual,.progreso-facturacion', [
                'porcentaje' => 50.0,
                'procesados' => 25,
                'total' => 50,
                'estado' => 'procesando',
                'cargosGenerados' => 30,
                'errores' => [],
                'mensaje' => 'Procesando bloque...',
            ])
            ->assertSet('porcentaje', 50.0)
            ->assertSet('procesados', 25)
            ->assertSet('total', 50)
            ->assertSet('cargosGenerados', 30)
            ->assertSet('procesando', true);
    }

    /**
     * Verifica que los logs de facturación se registran en el canal 'sistemas' (storage/logs/sistemas.log).
     */
    public function test_facturacion_registra_logs_en_canal_sistemas(): void
    {
        $logPath = storage_path('logs/sistemas.log');
        $bytesAntes = file_exists($logPath) ? filesize($logPath) : 0;

        $service = app(FacturacionService::class);
        $service->facturar(fecha: '2026-11-01', chunkSize: 10, chunkPauseMicroseconds: 0);

        $this->assertFileExists($logPath);
        $this->assertGreaterThan($bytesAntes, filesize($logPath));

        $contenido = file_get_contents($logPath);
        $this->assertStringContainsString('FacturacionService: Facturación mensual completada', $contenido);
    }
}
