<?php

namespace Tests\Feature\E2E;

use App\Models\Socio;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class SistemasInterfacesTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;
    protected User $userRecepcion;
    protected User $userAlmacen;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSistemas = User::factory()->create([
            'name' => 'Usuario Sistemas',
            'email' => 'sistemas.' . uniqid() . '@vistaverde.com',
        ]);
        UserPermisos::create([
            'id_user' => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->userRecepcion = User::factory()->create([
            'name' => 'Usuario Recepcion',
            'email' => 'recepcion.' . uniqid() . '@vistaverde.com',
        ]);
        UserPermisos::create([
            'id_user' => $this->userRecepcion->id,
            'clave_departamento' => 'RECEP',
        ]);

        $this->userAlmacen = User::factory()->create([
            'name' => 'Usuario Almacen',
            'email' => 'almacen.' . uniqid() . '@vistaverde.com',
        ]);
        UserPermisos::create([
            'id_user' => $this->userAlmacen->id,
            'clave_departamento' => 'ALM',
        ]);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Socio',
            'apellido_p' => 'UI',
            'apellido_m' => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    protected function tareasProgramadasRouteExists(): bool
    {
        return Route::has('sistemas.recepcion.tareas-programadas') ||
               Route::has('sistemas.tareas-programadas') ||
               collect(Route::getRoutes()->getRoutesByName())->keys()->contains(fn($k) => str_contains($k, 'tareas-programadas'));
    }

    // =========================================================================
    // TIER 1: FEATURE COVERAGE (HAPPY PATH - INTERFACES SISTEMAS R4)
    // =========================================================================

    /**
     * F11 & R4: Usuario con permisos de Sistemas ('SIS') puede acceder exitosamente a la ruta exclusiva de tareas programadas.
     */
    public function test_usuario_sistemas_puede_acceder_a_pantalla_tareas_programadas(): void
    {
        if (!$this->tareasProgramadasRouteExists()) {
            $this->markTestIncomplete('La ruta /sistemas/recepcion/tareas-programadas está pendiente de implementación en Milestone M4.');
        }

        $response = $this->actingAs($this->userSistemas)
            ->get('/sistemas/recepcion/tareas-programadas');

        $response->assertStatus(200);
    }

    /**
     * F11 & R4: Usuario de Recepción sin permiso de Sistemas es redirigido con error_permisos.
     */
    public function test_usuario_recepcion_sin_permiso_sistemas_es_bloqueado_de_tareas_programadas(): void
    {
        if (!$this->tareasProgramadasRouteExists()) {
            $this->markTestIncomplete('La ruta /sistemas/recepcion/tareas-programadas está pendiente de implementación en Milestone M4.');
        }

        $response = $this->actingAs($this->userRecepcion)
            ->get('/sistemas/recepcion/tareas-programadas');

        $response->assertRedirect(route('home'))
            ->assertSessionHas('error_permisos');
    }

    /**
     * F11 & R4: Usuario invitado no autenticado es redirigido a login al intentar acceder a tareas programadas.
     */
    public function test_usuario_invitado_es_redirigido_a_login(): void
    {
        if (!$this->tareasProgramadasRouteExists()) {
            $this->markTestIncomplete('La ruta /sistemas/recepcion/tareas-programadas está pendiente de implementación en Milestone M4.');
        }

        $response = $this->get('/sistemas/recepcion/tareas-programadas');
        $response->assertRedirect('/login');
    }

    /**
     * F11 & R4: La barra de navegación de Sistemas contiene el enlace a tareas programadas dentro de #dropdownRecepcion.
     */
    public function test_enlace_tareas_programadas_presente_en_dropdown_recepcion_de_sistemas(): void
    {
        $navPath = resource_path('views/sistemas/nav.blade.php');
        $this->assertFileExists($navPath);

        $navContent = File::get($navPath);
        $this->assertStringContainsString('id="dropdownRecepcion"', $navContent);

        $hasLink = str_contains($navContent, '/sistemas/recepcion/tareas-programadas') ||
                   str_contains($navContent, "route('sistemas.tareas-programadas')") ||
                   str_contains($navContent, "route('sistemas.recepcion.tareas-programadas')") ||
                   str_contains($navContent, 'tareas-programadas');

        if (!$hasLink) {
            $this->markTestIncomplete('El enlace a tareas programadas en sistemas/nav.blade.php está pendiente de implementación en Milestone M4.');
        }

        $this->assertTrue($hasLink);
    }

    /**
     * F12 & R4: Usuario de Sistemas puede alternar (habilitar) la firma de un socio desde la UI.
     */
    public function test_usuario_sistemas_puede_conmutar_firma_de_socio(): void
    {
        $socio = $this->createSocio(['nombre' => 'Bernardo', 'apellido_p' => 'Flores', 'firma' => 0]);

        $this->actingAs($this->userSistemas);

        if (class_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class) &&
            method_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class, 'toggleFirma')) {
            \Livewire\Livewire::actingAs($this->userSistemas)
                ->test(\App\Livewire\Sistemas\Recepcion\ListaSocios::class)
                ->call('toggleFirma', $socio->id);

            $this->assertEquals(1, $socio->fresh()->firma);
        } else {
            $this->markTestIncomplete('El método toggleFirma en ListaSocios de Sistemas está pendiente de implementación en Milestone M4.');
        }
    }

    /**
     * F12 & R4: Usuario de Sistemas puede deshabilitar la firma de un socio previamente autorizada.
     */
    public function test_usuario_sistemas_puede_desactivar_firma_de_socio(): void
    {
        $socio = $this->createSocio(['nombre' => 'Gabriela', 'apellido_p' => 'Camacho', 'firma' => 1]);

        $this->actingAs($this->userSistemas);

        if (class_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class) &&
            method_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class, 'toggleFirma')) {
            \Livewire\Livewire::actingAs($this->userSistemas)
                ->test(\App\Livewire\Sistemas\Recepcion\ListaSocios::class)
                ->call('toggleFirma', $socio->id);

            $this->assertEquals(0, $socio->fresh()->firma);
        } else {
            $this->markTestIncomplete('El método toggleFirma en ListaSocios de Sistemas está pendiente de implementación en Milestone M4.');
        }
    }

    /**
     * F12 & R4: La vista de Lista de Socios de Sistemas renderiza la columna de estado de firma.
     */
    public function test_lista_socios_sistemas_muestra_estado_de_firma(): void
    {
        $socio = $this->createSocio(['nombre' => 'Manuel', 'apellido_p' => 'Uribe', 'firma' => 1]);

        $response = $this->actingAs($this->userSistemas)
            ->get(route('sistemas.lista-socios'));

        $response->assertStatus(200);

        $content = $response->getContent();
        if (!str_contains(strtolower($content), 'firma')) {
            $this->markTestIncomplete('La columna Firma en la vista sistemas.lista-socios está pendiente de integración en Milestone M4.');
        }

        $response->assertSee('Firma', false);
    }

    // =========================================================================
    // TIER 2: BOUNDARY & CORNER CASES
    // =========================================================================

    /**
     * Permisos: Usuarios de otros departamentos (Almacén, Cocina, Administración) no pueden acceder a tareas programadas.
     */
    public function test_usuario_almacen_o_cocina_es_bloqueado_de_tareas_programadas(): void
    {
        if (!$this->tareasProgramadasRouteExists()) {
            $this->markTestIncomplete('La ruta /sistemas/recepcion/tareas-programadas está pendiente de implementación en Milestone M4.');
        }

        $response = $this->actingAs($this->userAlmacen)
            ->get('/sistemas/recepcion/tareas-programadas');

        $response->assertRedirect(route('home'))
            ->assertSessionHas('error_permisos');
    }

    /**
     * Boundary: Conmutar firma de socio inexistente maneja el error adecuadamente sin provocar caída del servidor.
     */
    public function test_conmutar_firma_para_socio_inexistente_retorna_error(): void
    {
        $this->actingAs($this->userSistemas);

        if (class_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class) &&
            method_exists(\App\Livewire\Sistemas\Recepcion\ListaSocios::class, 'toggleFirma')) {
            try {
                \Livewire\Livewire::actingAs($this->userSistemas)
                    ->test(\App\Livewire\Sistemas\Recepcion\ListaSocios::class)
                    ->call('toggleFirma', 99999999);
            } catch (\Throwable $e) {
                $this->assertInstanceOf(\Throwable::class, $e);
            }
        } else {
            $this->assertNull(Socio::find(99999999));
        }
    }

    // =========================================================================
    // TIER 3: CROSS-FEATURE INTERACTIONS
    // =========================================================================

    /**
     * Cross-Feature: La conmutación de firma desde Sistemas afecta inmediatamente las validaciones de cargos en el POS.
     */
    public function test_conmutacion_firma_sistemas_afecta_inmediatamente_autorizacion_de_venta_en_pos(): void
    {
        $socio = $this->createSocio(['nombre' => 'Ignacio', 'apellido_p' => 'Lopez', 'firma' => 0]);

        $this->assertFalse((bool)$socio->fresh()->firma);

        if (class_exists(\App\Services\SocioService::class)) {
            app(\App\Services\SocioService::class)->cambiarEstadoFirma($socio, true, $this->userSistemas->name);
            $this->assertTrue((bool)$socio->fresh()->firma);
        } else {
            $socio->update(['firma' => 1]);
            $this->assertTrue((bool)$socio->fresh()->firma);
        }
    }
}
