<?php

namespace Tests\Feature\E2E;

use App\Constants\LockersConstants;
use App\Livewire\Lockers\Movimientos\Principal;
use App\Models\HistorialAsignacionLocker;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\LockerService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use Tests\TestCase;

class ConsolidacionAuditoriaLockersTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioLockers;
    protected int $lockerSeq = 55000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioLockers = User::factory()->create([
            'name'  => 'Operador Lockers Test',
            'email' => 'lockers.test.' . uniqid() . '@vistaverde.test',
        ]);

        UserPermisos::create([
            'id_user'            => $this->usuarioLockers->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_LOCKERS,
        ]);

        $this->actingAs($this->usuarioLockers);
    }

    protected function crearSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre'         => 'Carlos',
            'apellido_p'     => 'Mendoza',
            'apellido_m'     => 'Ruiz',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'socio.lockers.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ], $overrides));
    }

    protected function siguienteNumeroLocker(): int
    {
        do {
            $this->lockerSeq++;
            if ($this->lockerSeq > 65000) {
                $this->lockerSeq = 45000;
            }
        } while (Locker::where('numero', $this->lockerSeq)->exists());

        return $this->lockerSeq;
    }

    public function test_tabla_movimiento_locker_eliminada_y_historial_asignacion_conservado(): void
    {
        $this->assertFalse(
            Schema::hasTable('movimiento_locker'),
            'La tabla movimiento_locker debe haber sido eliminada tras consolidarse en movimientos_auditoria.'
        );
        $this->assertTrue(
            Schema::hasTable('historial_asignacion_locker'),
            'La tabla historial_asignacion_locker debe conservarse para el control de intervalos de ocupación.'
        );
    }

    public function test_ciclo_completo_locker_service_audita_en_movimientos_auditoria_con_payload_estandarizado(): void
    {
        $socio = $this->crearSocio([
            'nombre'     => 'Roberto',
            'apellido_p' => 'Gomez',
            'apellido_m' => 'Bolaños',
        ]);

        $integrante = IntegrantesSocio::create([
            'id_socio'              => $socio->id,
            'nombre_integrante'     => 'Sofia',
            'apellido_p_integrante' => 'Gomez',
            'apellido_m_integrante' => 'Vega',
            'parentesco'            => 'HIJA',
        ]);

        $locker1 = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);
        $locker2 = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        $lockerService = app(LockerService::class);

        // 1. Asignación normal a integrante
        $lockerService->asignarLocker(
            $locker1->seccion,
            (string) $locker1->numero,
            [
                'id_socio'      => $socio->id,
                'id_integrante' => $integrante->id,
                'nombre'        => $integrante->nombre_integrante,
                'apellido_p'    => $integrante->apellido_p_integrante,
                'apellido_m'    => $integrante->apellido_m_integrante,
            ],
            $this->usuarioLockers->name,
            'Asignación inicial a integrante'
        );

        $movAsig = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ASIGNACION_LOCKER)
            ->latest('id')
            ->first();

        $this->assertNotNull($movAsig);
        $this->assertEquals($socio->id, $movAsig->id_socio);
        $this->assertEquals($locker1->numero, $movAsig->datos_nuevos['numero']);
        $this->assertEquals($locker1->seccion, $movAsig->datos_nuevos['seccion']);
        $this->assertEquals('Sofia Gomez Vega', $movAsig->datos_nuevos['nombre_asignado']);
        $this->assertDatabaseHas('historial_asignacion_locker', [
            'id_locker' => $locker1->id_locker,
            'id_socio'  => $socio->id,
            'nombre'    => 'Sofia Gomez Vega',
            'fecha_fin' => null,
        ]);

        // 2. Remoción de integrante (pasa a titular sin liberar locker)
        $lockerService->removerIntegrante($locker1->id_locker, $this->usuarioLockers->name, 'Baja de integrante');

        $movRem = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_REMOCION_INTEGRANTE_LOCKER)
            ->latest('id')
            ->first();

        $this->assertNotNull($movRem);
        $this->assertEquals('Sofia Gomez Vega', $movRem->datos_anteriores['nombre_asignado']);
        $this->assertEquals('Roberto Gomez Bolaños', $movRem->datos_nuevos['nombre_asignado']);
        $this->assertEquals($locker1->numero, $movRem->datos_nuevos['numero']);

        // 3. Transferencia de locker1 -> locker2
        $lockerService->transferirLocker(
            $locker1->id_locker,
            $locker2->id_locker,
            $this->usuarioLockers->name,
            'Cambio de pasillo'
        );

        $movTrans = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_TRANSFERENCIA_LOCKER)
            ->latest('id')
            ->first();

        $this->assertNotNull($movTrans);
        $this->assertEquals($locker1->numero, $movTrans->datos_anteriores['numero']);
        $this->assertEquals($locker2->numero, $movTrans->datos_nuevos['numero']);
        $this->assertEquals('Roberto Gomez Bolaños', $movTrans->datos_nuevos['nombre_asignado']);

        // 4. Baja de locker2
        $lockerService->bajaLocker($locker2->id_locker, $this->usuarioLockers->name, 'Entrega de llave');

        $movBaja = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker2->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_LOCKER)
            ->latest('id')
            ->first();

        $this->assertNotNull($movBaja);
        $this->assertEquals($locker2->numero, $movBaja->datos_anteriores['numero']);
        $this->assertEquals('Roberto Gomez Bolaños', $movBaja->datos_anteriores['nombre_asignado']);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $movBaja->datos_nuevos['estado_actual']);
        $this->assertEquals(
            0,
            HistorialAsignacionLocker::where('id_locker', $locker2->id_locker)->whereNull('fecha_fin')->count()
        );

        // 5. Asignación excepcional + baja
        $lockerService->asignarLockerExcep((string) $locker1->id_locker, $this->usuarioLockers->name, 'Uso temporal staff');
        $movExcep = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ASIGNACION_LOCKER)
            ->latest('id')
            ->first();
        $this->assertNotNull($movExcep);
        $this->assertTrue((bool) ($movExcep->datos_nuevos['excepcional'] ?? false));

        $lockerService->bajaLocker($locker1->id_locker, $this->usuarioLockers->name, 'Fin uso temporal');

        // 6. Mantenimiento entrada y salida
        $lockerService->mandarAMantenimiento($locker1->id_locker, $this->usuarioLockers->name, 'Cerradura dañada');
        $movMantIn = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_MANTENIMIENTO_LOCKER)
            ->latest('id')
            ->first();
        $this->assertNotNull($movMantIn);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[2], $movMantIn->datos_nuevos['estado_actual']);

        $lockerService->salirDeMantenimiento($locker1->id_locker, $this->usuarioLockers->name, 'Cerradura reparada');
        $movMantOut = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker1->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_SALIDA_MANTENIMIENTO_LOCKER)
            ->latest('id')
            ->first();
        $this->assertNotNull($movMantOut);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $movMantOut->datos_nuevos['estado_actual']);
    }

    public function test_livewire_principal_consulta_y_filtra_movimientos_desde_movimientos_auditoria(): void
    {
        $socio = $this->crearSocio([
            'nombre'     => 'Elena',
            'apellido_p' => 'Poniatowska',
            'apellido_m' => 'Amor',
        ]);

        $integrante = IntegrantesSocio::create([
            'id_socio'              => $socio->id,
            'nombre_integrante'     => 'Ximena',
            'apellido_p_integrante' => 'Poniatowska',
            'apellido_m_integrante' => 'Unica',
            'parentesco'            => 'HIJA',
        ]);

        $lockerA = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['DAMAS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);
        $lockerB = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['DAMAS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        $lockerService = app(LockerService::class);
        $lockerService->asignarLocker(
            $lockerA->seccion,
            (string) $lockerA->numero,
            [
                'id_socio'      => $socio->id,
                'id_integrante' => $integrante->id,
                'nombre'        => $integrante->nombre_integrante,
                'apellido_p'    => $integrante->apellido_p_integrante,
                'apellido_m'    => $integrante->apellido_m_integrante,
            ],
            $this->usuarioLockers->name,
            'ObservacionUnicaFiltro99'
        );

        $lockerService->transferirLocker(
            $lockerA->id_locker,
            $lockerB->id_locker,
            $this->usuarioLockers->name,
            'TrasladoDamasUnico'
        );

        // 1. Muestra movimientos del día actual con formato de locker y transferencia
        Livewire::actingAs($this->usuarioLockers)
            ->test(Principal::class)
            ->assertSee("#{$lockerA->numero} → #{$lockerB->numero}")
            ->assertSee('DAMAS')
            ->assertSee('Ximena Poniatowska Unica')
            ->assertSee('ObservacionUnicaFiltro99')
            ->assertSee('Operador Lockers Test');

        // 2. Búsqueda por nombre de integrante y número de locker
        Livewire::actingAs($this->usuarioLockers)
            ->test(Principal::class)
            ->set('search', 'ObservacionUnicaFiltro99')
            ->assertSee('ObservacionUnicaFiltro99')
            ->assertDontSee('TrasladoDamasUnico');

        // 3. Filtro por fecha sin movimientos oculta los de hoy
        Livewire::actingAs($this->usuarioLockers)
            ->test(Principal::class)
            ->set('date_search', '2020-01-01')
            ->assertDontSee('ObservacionUnicaFiltro99')
            ->assertSee('No se encontraron movimientos de lockers para los filtros seleccionados.');
    }
}
