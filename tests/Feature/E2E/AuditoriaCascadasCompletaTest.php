<?php

namespace Tests\Feature\E2E;

use App\Constants\LockersConstants;
use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\DetalleAnualidad;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\CuotaService;
use App\Services\FacturacionService;
use App\Services\LockerService;
use App\Services\SocioService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class AuditoriaCascadasCompletaTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioRecepcion;
    protected int $lockerSeq = 58000;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioRecepcion = User::factory()->create([
            'name'  => 'Operador Recepcion Cascada',
            'email' => 'recep.cascada.' . uniqid() . '@vistaverde.test',
        ]);

        UserPermisos::create([
            'id_user'            => $this->usuarioRecepcion->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_RECEPCION,
        ]);

        $this->actingAs($this->usuarioRecepcion);
    }

    protected function siguienteNumeroLocker(): int
    {
        do {
            $this->lockerSeq++;
            if ($this->lockerSeq > 65000) {
                $this->lockerSeq = 46000;
            }
        } while (Locker::where('numero', $this->lockerSeq)->exists());

        return $this->lockerSeq;
    }

    protected function asegurarMembresiaYCuotas(string $clave, string $desc, float $montoMen, ?float $montoIna = null): array
    {
        Membresias::firstOrCreate(
            ['clave' => $clave],
            [
                'descripcion'                => $desc,
                'consumo_minimo'             => 0,
                'disponible'                 => true,
                'disponible_tareas_programas' => true,
            ]
        );

        $cuotaMen = Cuota::firstOrCreate(
            ['clave_membresia' => $clave, 'tipo' => 'MEN'],
            ['descripcion' => "MENSUALIDAD {$clave}", 'monto' => $montoMen]
        );

        $cuotaIna = null;
        if ($montoIna !== null) {
            $cuotaIna = Cuota::firstOrCreate(
                ['clave_membresia' => $clave, 'tipo' => 'INA'],
                ['descripcion' => "INACTIVA {$clave}", 'monto' => $montoIna]
            );
        }

        return [$cuotaMen, $cuotaIna];
    }

    /**
     * Reproduce el escenario exacto reportado (Socio 7865):
     * Alta de socio + cuotas fijas de locker (sin id_locker) y resguardo de carrito + baja temporal manual.
     * Verifica que las 3 cuotas eliminadas emitan BAJA_CUOTA_FIJA con prefijo de cascada y descripción legible.
     */
    public function test_baja_temporal_audita_todas_las_cuotas_eliminadas_incluyendo_locker_sin_id_y_resguardo(): void
    {
        [$cuotaInd] = $this->asegurarMembresiaYCuotas('CAS-IND', 'MEMBRESIA INDIVIDUAL CASCADA', 1800.00);
        $cuotaLocker = Cuota::create(['descripcion' => 'RENTA LOCKER MENSUAL CASCADA', 'tipo' => 'MEN-LOC', 'monto' => 250.00]);
        $cuotaResguardo = Cuota::create(['descripcion' => 'RESGUARDO DE CARRITO CASCADA', 'tipo' => 'MEN-RES', 'monto' => 400.00]);

        $socioService = app(SocioService::class);
        $cuotaService = app(CuotaService::class);

        // 1. Registrar socio (emite ALTA_SOCIO + ASIGNACION_CUOTA_FIJA en cascada para cuota base)
        $socio = $socioService->registrarSocio(
            [
                'nombre'         => 'Pedro',
                'apellido_p'     => 'Paramo',
                'apellido_m'     => 'Comala',
                'fecha_registro' => now()->toDateString(),
                'correo1'        => 'pedro.cascada.' . uniqid() . '@vistaverde.test',
                'firma'          => 0,
            ],
            ['CAS-IND']
        );

        $this->assertEquals(
            1,
            MovimientoAuditoria::porSocio($socio->id)
                ->porTipo(MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA)
                ->count(),
            'El alta de socio debe auditar la asignación en cascada de su cuota base de membresía.'
        );

        // 2. Asignar cuotas fijas: locker sin id_locker y resguardo de carrito
        $scLockerSinId = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, null);
        $scResguardo = $cuotaService->asignarCuotaFija($socio, $cuotaResguardo, null, null);

        // 3. Ejecutar baja temporal manual
        $socioService->bajaTemporal($socio, 'Baja temporal solicitada por socio');

        // Todas las cuotas deben estar eliminadas
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->count());

        // Deben existir exactamente 3 registros BAJA_CUOTA_FIJA (membresía + locker sin id + resguardo)
        $bajasCuota = MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)
            ->get();

        $this->assertCount(3, $bajasCuota);

        $descripcionesBaja = $bajasCuota->map(fn($m) => $m->datos_anteriores['descripcion_cuota'] ?? null)->all();
        $this->assertContains($cuotaInd->descripcion, $descripcionesBaja);
        $this->assertContains('RENTA LOCKER MENSUAL CASCADA', $descripcionesBaja);
        $this->assertContains('RESGUARDO DE CARRITO CASCADA', $descripcionesBaja);

        foreach ($bajasCuota as $mov) {
            $this->assertStringContainsString('[Cascada automática - baja temporal]', (string) $mov->descripcion);
        }

        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLockerSinId->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scResguardo->id]);
    }

    /**
     * Baja temporal con múltiples membresías + locker físico:
     * - Audita BAJA_MEMBRESIA en cascada para la membresía secundaria eliminada.
     * - Audita BAJA_LOCKER y exactamente 1 BAJA_CUOTA_FIJA para la cuota del locker físico (cero duplicados).
     */
    public function test_baja_temporal_multimembresia_y_locker_fisico_sin_duplicar_auditorias(): void
    {
        $this->asegurarMembresiaYCuotas('CAS-FAM', 'MEMBRESIA FAMILIAR CASCADA', 3200.00);
        $this->asegurarMembresiaYCuotas('CAS-EVE', 'MEMBRESIA EVENTUAL CASCADA', 900.00);
        $cuotaLocker = Cuota::create(['descripcion' => 'LOCKER CABALLEROS CASCADA', 'tipo' => 'MEN-LOC', 'monto' => 250.00]);

        $socioService = app(SocioService::class);
        $cuotaService = app(CuotaService::class);

        $socio = $socioService->registrarSocio(
            [
                'nombre'         => 'Juan',
                'apellido_p'     => 'Rulfo',
                'apellido_m'     => 'Vizcaino',
                'fecha_registro' => now()->toDateString(),
                'correo1'        => 'rulfo.cascada.' . uniqid() . '@vistaverde.test',
                'firma'          => 0,
            ],
            ['CAS-FAM', 'CAS-EVE']
        );

        $locker = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        $scLocker = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, $locker->id_locker);

        $socioService->bajaTemporal($socio, 'Baja temporal multi');

        // Membresía secundaria CAS-EVE eliminada y auditada con BAJA_MEMBRESIA en cascada
        $bajaMbSec = MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_BAJA_MEMBRESIA)
            ->where('entidad_id', 'CAS-EVE')
            ->first();
        $this->assertNotNull($bajaMbSec);
        $this->assertStringContainsString('[Cascada automática - baja temporal]', (string) $bajaMbSec->descripcion);

        // Locker liberado con BAJA_LOCKER
        $this->assertEquals(1, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_LOCKER)->count());

        // Cuota del locker físico auditada exactamente UNA vez (sin duplicado entre LockerService y SocioService)
        $this->assertEquals(
            1,
            MovimientoAuditoria::porSocio($socio->id)
                ->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)
                ->where('entidad_id', (string) $scLocker->id)
                ->count()
        );

        // Total de cuotas dadas de baja: CAS-FAM + CAS-EVE + locker físico = 3
        $this->assertEquals(
            3,
            MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count()
        );
    }

    /**
     * Baja definitiva: audita BAJA_CUOTA_FIJA de lockers (físico y sin id_locker) y conserva resguardo y membresía.
     */
    public function test_baja_definitiva_audita_baja_de_cuotas_locker_y_conserva_resguardo(): void
    {
        $this->asegurarMembresiaYCuotas('CAS-DEF', 'MEMBRESIA DEF CASCADA', 2000.00);
        $cuotaLocker = Cuota::create(['descripcion' => 'LOCKER DAMAS DEF', 'tipo' => 'MEN-LOC', 'monto' => 250.00]);
        $cuotaResguardo = Cuota::create(['descripcion' => 'RESGUARDO CARRITO DEF', 'tipo' => 'MEN-RES', 'monto' => 350.00]);

        $socioService = app(SocioService::class);
        $cuotaService = app(CuotaService::class);

        $socio = $socioService->registrarSocio(
            [
                'nombre'         => 'Rosario',
                'apellido_p'     => 'Castellanos',
                'apellido_m'     => 'Figueroa',
                'fecha_registro' => now()->toDateString(),
                'correo1'        => 'rosario.def.' . uniqid() . '@vistaverde.test',
                'firma'          => 0,
            ],
            ['CAS-DEF']
        );

        $locker = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['DAMAS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        $scLockerFisico = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, $locker->id_locker);
        $scLockerSinId = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, null);
        $scResguardo = $cuotaService->asignarCuotaFija($socio, $cuotaResguardo, null, null);

        $socioService->bajaDefinitiva($socio, 'Baja definitiva test');

        // Resguardo sobrevive; los dos lockers se eliminan y auditan (1 cada uno, sin duplicados)
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scResguardo->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLockerFisico->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLockerSinId->id]);

        $this->assertEquals(
            2,
            MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count()
        );
    }

    /**
     * Coordinación sin duplicados entre CuotaService::darDeBajaCuotaFija y LockerService::bajaLocker.
     */
    public function test_baja_locker_directa_y_via_cuota_service_auditan_sin_duplicados(): void
    {
        $cuotaLocker = Cuota::create(['descripcion' => 'LOCKER COORD', 'tipo' => 'MEN-LOC', 'monto' => 250.00]);
        $socio = Socio::create([
            'nombre'         => 'Octavio',
            'apellido_p'     => 'Paz',
            'apellido_m'     => 'Lozano',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'paz.coord.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ]);

        $cuotaService = app(CuotaService::class);
        $lockerService = app(LockerService::class);

        // A. Baja vía CuotaService (debe generar 1 BAJA_LOCKER + 1 BAJA_CUOTA_FIJA)
        $locker1 = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);
        $sc1 = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, $locker1->id_locker);
        $cuotaService->darDeBajaCuotaFija($sc1, 'Baja desde cuotas');

        $this->assertEquals(1, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_LOCKER)->count());
        $this->assertEquals(1, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count());

        // B. Baja directa vía LockerService (debe generar +1 BAJA_LOCKER + +1 BAJA_CUOTA_FIJA en cascada)
        $locker2 = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);
        $sc2 = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, $locker2->id_locker);
        $lockerService->bajaLocker($locker2->id_locker, $this->usuarioRecepcion->name, 'Entrega llave directa');

        $this->assertEquals(2, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_LOCKER)->count());
        $this->assertEquals(2, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count());

        $movCuota2 = MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)
            ->where('entidad_id', (string) $sc2->id)
            ->first();
        $this->assertNotNull($movCuota2);
        $this->assertStringContainsString('[Cascada automática - baja de locker', (string) $movCuota2->descripcion);
    }

    /**
     * Ciclo completo de membresías en SocioService: cambio estado MEN->INA (CAMBIO_CUOTA_FIJA)
     * y cambio de tipo de membresía (BAJA_CUOTA_FIJA + ASIGNACION_CUOTA_FIJA).
     */
    public function test_cambios_de_membresia_auditan_ciclo_de_vida_de_cuotas(): void
    {
        $this->asegurarMembresiaYCuotas('CAS-M1', 'MEMBRESIA M1 INDIVIDUAL', 1500.00, 600.00);
        $this->asegurarMembresiaYCuotas('CAS-M2', 'MEMBRESIA M2 FAMILIAR', 2800.00);

        $socioService = app(SocioService::class);
        $socio = $socioService->registrarSocio(
            [
                'nombre'         => 'Carlos',
                'apellido_p'     => 'Fuentes',
                'apellido_m'     => 'Macias',
                'fecha_registro' => now()->toDateString(),
                'correo1'        => 'fuentes.mem.' . uniqid() . '@vistaverde.test',
                'firma'          => 0,
            ],
            ['CAS-M1']
        );

        // MEN -> INA actualiza id_cuota y emite CAMBIO_CUOTA_FIJA
        $socioService->cambiarEstadoMembresia($socio, 'CAS-M1', 'INA', null, 'Viaje prolongado');
        $this->assertEquals(
            1,
            MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA)->count()
        );

        // Cambio CAS-M1 -> CAS-M2 da de baja cuota vieja y asigna nueva
        $socioService->cambiarMembresia($socio, 'CAS-M1', 'CAS-M2', null, 'Upgrade familiar', 'MEN');
        $this->assertEquals(
            1,
            MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count()
        );
        $this->assertEquals(
            2,
            MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA)->count()
        );
    }

    /**
     * Anualidades: activación audita cuotas eliminadas y membresías canceladas;
     * vencimiento en FacturacionService audita la regeneración de cuotas mensuales.
     */
    public function test_anualidades_auditan_cuotas_eliminadas_membresias_canceladas_y_regeneracion_al_vencer(): void
    {
        [$cuotaMenA] = $this->asegurarMembresiaYCuotas('CAS-ANUA', 'MEMBRESIA ANU A', 1600.00);
        [$cuotaMenB] = $this->asegurarMembresiaYCuotas('CAS-ANUB', 'MEMBRESIA ANU B', 900.00);
        $cuotaAnuA = Cuota::firstOrCreate(
            ['clave_membresia' => 'CAS-ANUA', 'tipo' => 'ANU'],
            ['descripcion' => 'ANUALIDAD CAS-ANUA', 'monto' => 16000.00]
        );

        $socio = Socio::create([
            'nombre'         => 'Alfonso',
            'apellido_p'     => 'Reyes',
            'apellido_m'     => 'Ochoa',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'reyes.anu.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ]);

        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'CAS-ANUA', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'CAS-ANUB', 'estado' => 'MEN']);

        $scA = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaMenA->id]);
        $scB = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaMenB->id]);

        $anualidad = Anualidad::create([
            'id_socio'              => $socio->id,
            'membresia_anterior'    => 1600.00,
            'incremento_anual'      => 0,
            'membresia_nueva'       => 1600.00,
            'descuento_membresia'   => 0,
            'descuento_extra'       => 0,
            'iva'                   => 0,
            'observaciones'         => 'Anualidad cascada test',
            'cuotas_fijas_eliminar' => [$scA->id],
            'membresias_cancelar'   => ['CAS-ANUB'],
            'clave_mem_f'           => 'CAS-ANUA',
            'estado_mem_f'          => 'MEN',
            'fecha_inicio'          => '2027-01-01',
            'fecha_fin'             => '2027-12-01',
            'total'                 => 16000.00,
        ]);

        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaAnuA->id,
            'descripcion'  => $cuotaAnuA->descripcion,
            'monto'        => $cuotaAnuA->monto,
        ]);

        // 1. Activación de anualidad: debe auditar BAJA_CUOTA_FIJA (scA + scB), BAJA_MEMBRESIA (CAS-ANUB) y ACTIVACION_ANUALIDAD
        $anualidad->activar();

        $this->assertSoftDeleted('socios_cuotas', ['id' => $scA->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scB->id]);
        $this->assertEquals(2, MovimientoAuditoria::porSocio($socio->id)->porTipo(MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)->count());
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio'        => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
            'entidad_id'      => 'CAS-ANUB',
        ]);

        // 2. Vencimiento en facturación batch (Enero 2028, sin sesión HTTP como en ProcesarFacturacionMensualJob):
        // debe regenerar cuota mensual y auditar ASIGNACION_CUOTA_FIJA con origen PROGRAMADO
        auth()->logout();
        app(FacturacionService::class)->facturar(
            fecha: '2028-01-01',
            chunkSize: 20,
            idUsuarioEjecutor: $this->usuarioRecepcion->id
        );

        $movRegen = MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA)
            ->latest('id')
            ->first();

        $this->assertNotNull($movRegen);
        $this->assertEquals(MovimientoAuditoria::ORIGEN_PROGRAMADO, $movRegen->origen);
        $this->assertEquals(MovimientoAuditoria::DEPTO_SISTEMAS, $movRegen->departamento);
        $this->assertEquals($this->usuarioRecepcion->id, $movRegen->id_usuario);
        $this->assertStringContainsString('[Cascada automática - vencimiento de anualidad', (string) $movRegen->descripcion);
    }
}
