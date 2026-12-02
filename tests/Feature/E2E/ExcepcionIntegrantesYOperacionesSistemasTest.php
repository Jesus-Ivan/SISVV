<?php

namespace Tests\Feature\E2E;

use App\Livewire\Recepcion\SociosEditar;
use App\Livewire\Sistemas\Recepcion\EditarCuotas;
use App\Livewire\Sistemas\Recepcion\ListaSocios;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\Membresias;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\IntegranteService;
use App\Services\SocioService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Livewire\Livewire;
use Tests\TestCase;

class ExcepcionIntegrantesYOperacionesSistemasTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioSistemas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioSistemas = User::factory()->create([
            'name'  => 'Sistemas Excepciones Test',
            'email' => 'sis.excepciones.' . uniqid() . '@vistaverde.test',
        ]);

        UserPermisos::create([
            'id_user'            => $this->usuarioSistemas->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_SISTEMAS,
        ]);

        $this->actingAs($this->usuarioSistemas);
    }

    protected function crearSocioIndividual(string $clave = 'EXC-IND'): Socio
    {
        Membresias::firstOrCreate(
            ['clave' => $clave],
            [
                'descripcion'                 => 'MEMBRESIA INDIVIDUAL EXCEPCION',
                'consumo_minimo'              => 0,
                'disponible'                  => true,
                'disponible_tareas_programas' => true,
            ]
        );

        Cuota::firstOrCreate(
            ['clave_membresia' => $clave, 'tipo' => 'MEN'],
            ['descripcion' => "MENSUALIDAD {$clave}", 'monto' => 1800.00]
        );

        $socio = Socio::create([
            'nombre'         => 'Gabriel',
            'apellido_p'     => 'Garcia',
            'apellido_m'     => 'Marquez',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'excepcion.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ]);

        SocioMembresia::create([
            'id_socio'        => $socio->id,
            'clave_membresia' => $clave,
            'estado'          => 'MEN',
        ]);

        return $socio;
    }

    public function test_columna_limite_integrantes_excepcion_existe_y_se_audita_al_actualizar(): void
    {
        $this->assertTrue(Schema::hasColumn('socios', 'limite_integrantes_excepcion'));

        $socio = $this->crearSocioIndividual();
        $this->assertNull($socio->limite_integrantes_excepcion);

        $socioService = app(SocioService::class);

        // Validar rechazo de valor 0
        $lanzoExcepcion = false;
        try {
            $socioService->actualizarExcepcionIntegrantes($socio, 0, 'Inválido');
        } catch (InvalidArgumentException $e) {
            $lanzoExcepcion = true;
        }
        $this->assertTrue($lanzoExcepcion, 'Debe lanzar InvalidArgumentException cuando el límite es menor a 1.');

        // Verificar configuración válida y auditoría
        $actualizado = $socioService->actualizarExcepcionIntegrantes($socio, 2, 'Autorización gerencial #42');
        $this->assertSame(2, $actualizado->limite_integrantes_excepcion);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_EXCEPCION_INTEGRANTES_SOCIO,
            'entidad_tipo'    => 'Socio',
            'entidad_id'      => (string) $socio->id,
            'id_socio'        => $socio->id,
            'descripcion'     => 'Autorización gerencial #42',
        ]);
    }

    public function test_excepcion_protege_integrantes_en_capacidad_edicion_y_baja_temporal(): void
    {
        $socio = $this->crearSocioIndividual();
        $socioService = app(SocioService::class);
        $integranteService = app(IntegranteService::class);

        // Sin excepción: individual no permite integrantes
        $capSin = $socioService->evaluarCapacidadIntegrantes($socio);
        $this->assertFalse($capSin['permitido']);
        $this->assertSame(0, $capSin['limite']);

        // Configurar excepción para máximo 2 integrantes
        $socio = $socioService->actualizarExcepcionIntegrantes($socio, 2, 'Acuerdo directivo');

        $capCon = $socioService->evaluarCapacidadIntegrantes($socio);
        $this->assertTrue($capCon['permitido']);
        $this->assertSame(2, $capCon['limite']);

        $int1 = $integranteService->registrar($socio, [
            'nombre_integrante'     => 'HijoUno',
            'apellido_p_integrante' => 'Garcia',
            'parentesco'            => 'HIJO',
        ]);
        $int2 = $integranteService->registrar($socio, [
            'nombre_integrante'     => 'HijoDos',
            'apellido_p_integrante' => 'Garcia',
            'parentesco'            => 'HIJO',
        ]);

        // Ya alcanzó el tope excepcional de 2
        $capLleno = $socioService->evaluarCapacidadIntegrantes($socio);
        $this->assertFalse($capLleno['permitido']);
        $this->assertSame(2, $capLleno['limite']);

        // Sincronizar membresías (ej. al editar datos del socio) NO debe eliminar los 2 integrantes
        $socioService->sincronizarMembresias($socio, ['EXC-IND' => 'MEN']);
        $this->assertEquals(2, IntegrantesSocio::where('id_socio', $socio->id)->count());

        // Registrar un 3° excedente directamente y ejecutar Baja Temporal: conserva los 2 primeros y solo baja el 3°
        $int3 = $integranteService->registrar($socio, [
            'nombre_integrante'     => 'HijoTres',
            'apellido_p_integrante' => 'Garcia',
            'parentesco'            => 'HIJO',
        ]);

        $socioService->bajaTemporal($socio, 'Baja temporal con excepción');

        $this->assertDatabaseHas('integrantes_socios', ['id' => $int1->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('integrantes_socios', ['id' => $int2->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('integrantes_socios', ['id' => $int3->id]);
    }

    public function test_socios_editar_y_tareas_programadas_respetan_excepcion_de_integrantes(): void
    {
        $socio = $this->crearSocioIndividual('EXC-UI');
        $socioService = app(SocioService::class);
        $integranteService = app(IntegranteService::class);

        $socio = $socioService->actualizarExcepcionIntegrantes($socio, 1, 'Excepción UI');
        $integranteService->registrar($socio, [
            'nombre_integrante'     => 'Dependiente',
            'apellido_p_integrante' => 'Unico',
            'parentesco'            => 'CONYUGE',
        ]);

        // En SociosEditar, guardar cambios sobre un socio individual con excepción=1 y 1 integrante NO abre modal de pérdida
        Livewire::actingAs($this->usuarioSistemas)
            ->test(SociosEditar::class, ['socio' => $socio, 'permisos' => null])
            ->call('saveSocio')
            ->assertNotDispatched('open-modal');

        $this->assertEquals(1, IntegrantesSocio::where('id_socio', $socio->id)->count());

        // En TareasProgramadas, programar BAJA_TEMPORAL_SOCIO no muestra advertencia de pérdida si la excepción cubre al integrante
        $component = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('tipo_tarea', TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO)
            ->set('id_socio', $socio->id);

        $this->assertNull($component->get('advertenciaIntegrantes'));
    }

    public function test_lista_socios_unifica_operaciones_en_modal_sin_badge_de_firma_en_tabla(): void
    {
        $socio = $this->crearSocioIndividual('EXC-LST');
        $integranteService = app(IntegranteService::class);

        $intEliminado = $integranteService->registrar($socio, [
            'nombre_integrante'     => 'Elena',
            'apellido_p_integrante' => 'Garcia',
            'parentesco'            => 'HIJA',
        ]);
        $integranteService->darDeBaja($intEliminado, 'Baja previa');

        $component = Livewire::actingAs($this->usuarioSistemas)
            ->test(ListaSocios::class)
            ->set('search', (string) $socio->id)
            ->assertSee('Operaciones')
            ->assertDontSee('Firma autorizada')
            ->assertDontSee('Sin firma')
            ->call('abrirOperaciones', $socio->id)
            ->assertDispatched('open-modal', name: 'modalOperacionesSocio');

        // 1. Cambiar a pestaña Integrantes e intentar reactivar integrante sin excepción -> debe bloquearse
        $component
            ->call('cambiarTab', 'integrantes')
            ->assertSet('tabActiva', 'integrantes')
            ->call('reactivarIntegrante', $intEliminado->id);
        $this->assertNotNull($component->get('modalError'));
        $this->assertSoftDeleted('integrantes_socios', ['id' => $intEliminado->id]);

        // 2. Configurar excepción a 1 desde el modal y reactivar directamente al integrante
        $component
            ->set('limiteExcepcionInput', '1')
            ->set('motivoExcepcion', 'Autorización en modal')
            ->call('guardarExcepcionIntegrantes')
            ->assertSet('modalError', null)
            ->assertSet('motivoExcepcion', 'Autorización en modal');

        $this->assertSame(1, $socio->fresh()->limite_integrantes_excepcion);

        // Al cerrar y volver a abrir el modal, debe seguir mostrando el motivo guardado desde auditoría
        $component
            ->call('cerrarOperaciones')
            ->call('abrirOperaciones', $socio->id)
            ->assertSet('limiteExcepcionInput', '1')
            ->assertSet('motivoExcepcion', 'Autorización en modal')
            ->call('cambiarTab', 'integrantes')
            ->assertSee('Autorización en modal');

        $component
            ->set('motivoReactivacionIntegrante', 'Reincorporación de hija autorizada')
            ->call('reactivarIntegrante', $intEliminado->id)
            ->assertSet('modalError', null)
            ->assertSet('motivoReactivacionIntegrante', '');

        $this->assertDatabaseHas('integrantes_socios', [
            'id'         => $intEliminado->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_INTEGRANTE,
            'id_socio'        => $socio->id,
            'descripcion'     => 'Reincorporación de hija autorizada',
        ]);

        // 3. Cambiar a pestaña Cuotas personalizadas -> renderiza EditarCuotas embebido y ruta standalone ya no existe
        $this->assertFalse(Route::has('sistemas.editar-cuotas'));

        $cuotaMen = Cuota::where('clave_membresia', 'EXC-LST')->where('tipo', 'MEN')->firstOrFail();
        $sc = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaMen->id,
        ]);

        $component
            ->call('cambiarTab', 'cuotas')
            ->assertSet('tabActiva', 'cuotas')
            ->assertSeeLivewire(EditarCuotas::class);

        Livewire::actingAs($this->usuarioSistemas)
            ->test(EditarCuotas::class, ['socio' => $socio])
            ->set('cuotas.0.monto_personalizado', '1250.50')
            ->set('cuotas.0.texto_concepto', 'DESC GERENCIA')
            ->set('cuotas.0.posicion_texto', 'derecha')
            ->call('guardar')
            ->assertSet('mensajeSuccess', 'Cuotas actualizadas correctamente.');

        $this->assertEquals(1250.50, (float) $sc->fresh()->monto_personalizado);
        $this->assertEquals('DESC GERENCIA', $sc->fresh()->texto_concepto);
        $this->assertEquals('derecha', $sc->fresh()->posicion_texto);

        // 4. Volver a General y alternar firma desde el modal
        $component
            ->call('cambiarTab', 'general')
            ->call('toggleFirma', $socio->id)
            ->assertSee("Firma habilitada exitosamente para el socio #{$socio->id}.");

        $this->assertSame(1, (int) $socio->fresh()->firma);

        // 5. Baja definitiva con motivo/observaciones personalizado desde el modal
        $component
            ->set('motivoBajaDefinitiva', 'Cambio de residencia autorizado por gerencia')
            ->call('deleteSocio', $socio->id)
            ->assertSet('motivoBajaDefinitiva', '')
            ->assertSee('Cambio de residencia autorizado por gerencia');

        $this->assertSoftDeleted('socios', ['id' => $socio->id]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            'id_socio'        => $socio->id,
            'descripcion'     => 'Cambio de residencia autorizado por gerencia',
        ]);

        // 6. Restaurar socio con motivo/observaciones personalizado desde el modal
        $component
            ->set('motivoReactivacionSocio', 'Reingreso autorizado tras liquidar saldo')
            ->call('restoreSocio', $socio->id)
            ->assertSet('motivoReactivacionSocio', '');

        $this->assertDatabaseHas('socios', [
            'id'         => $socio->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio'        => $socio->id,
            'descripcion'     => 'Reingreso autorizado tras liquidar saldo',
        ]);
    }
}
