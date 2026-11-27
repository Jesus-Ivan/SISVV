<?php

namespace Tests\Feature\E2E;

use App\Constants\LockersConstants;
use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\DetalleAnualidad;
use App\Models\EstadoCuenta;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Services\FacturacionService;
use App\Services\SocioService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class AnualidadesCasosBordeTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioSistema;
    protected int $lockerSequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioSistema = User::factory()->create([
            'name'  => 'Tester Anualidades',
            'email' => 'anualidades.' . uniqid() . '@vistaverde.com',
        ]);

        $this->actingAs($this->usuarioSistema);
        $this->lockerSequence = (int) (Locker::max('numero') ?? 1000);
    }

    protected function crearSocio(string $sufijo = ''): Socio
    {
        return Socio::create([
            'nombre'         => 'Socio ' . ($sufijo ?: uniqid()),
            'apellido_p'     => 'Anualidad',
            'apellido_m'     => 'Borde',
            'fecha_registro' => '2026-01-01',
            'correo1'        => 'socio.' . uniqid() . '@test.com',
        ]);
    }

    protected function crearMembresiaYCuotas(string $clave, float $montoMen = 1500.00, float $montoAnu = 15000.00): array
    {
        Membresias::firstOrCreate(
            ['clave' => $clave],
            ['descripcion' => "MEMBRESIA {$clave}"]
        );

        $cuotaMen = Cuota::firstOrCreate(
            ['clave_membresia' => $clave, 'tipo' => 'MEN'],
            ['descripcion' => "MENSUALIDAD {$clave}", 'monto' => $montoMen]
        );

        $cuotaAnu = Cuota::firstOrCreate(
            ['clave_membresia' => $clave, 'tipo' => 'ANU'],
            ['descripcion' => "ANUALIDAD {$clave}", 'monto' => $montoAnu]
        );

        return [$cuotaMen, $cuotaAnu];
    }

    protected function crearCuotasLocker(): array
    {
        $cuotaLocMen = Cuota::where('descripcion', 'like', '%LOCKER%')
            ->where('tipo', 'like', '%MEN%')
            ->first()
            ?? Cuota::where('tipo', 'like', '%LOC%')
                ->where('tipo', 'like', '%MEN%')
                ->first()
            ?? Cuota::create([
                'descripcion'     => 'LOCKER MENSUAL TEST',
                'monto'           => 350.00,
                'tipo'            => 'LOC_MEN',
                'clave_membresia' => null,
            ]);

        $cuotaLocAnu = Cuota::where(function ($q) {
            $q->where('descripcion', 'like', '%LOCKER%')
                ->orWhere('tipo', 'like', '%LOC%');
        })
            ->where('tipo', 'like', '%ANU%')
            ->first()
            ?? Cuota::create([
                'descripcion'     => 'ANUALIDAD LOCKER TEST',
                'monto'           => 3500.00,
                'tipo'            => 'LOC_ANU',
                'clave_membresia' => null,
            ]);

        return [$cuotaLocMen, $cuotaLocAnu];
    }

    protected function crearCuotasResguardo(): array
    {
        $cuotaResMen = Cuota::where('tipo', 'like', '%RES%')
            ->where('tipo', 'like', '%MEN%')
            ->first()
            ?? Cuota::create([
                'descripcion'     => 'RESGUARDO CARRITO MENSUAL TEST',
                'monto'           => 400.00,
                'tipo'            => 'RES_MEN',
                'clave_membresia' => null,
            ]);

        $cuotaResAnu = Cuota::where('tipo', 'like', '%RES%')
            ->where('tipo', 'like', '%ANU%')
            ->first()
            ?? Cuota::create([
                'descripcion'     => 'ANUALIDAD RESGUARDO CARRITO TEST',
                'monto'           => 4000.00,
                'tipo'            => 'RES_ANU',
                'clave_membresia' => null,
            ]);

        return [$cuotaResMen, $cuotaResAnu];
    }

    protected function crearLocker(?int $idSocio = null, bool $ocupado = true): Locker
    {
        $this->lockerSequence++;

        return Locker::create([
            'numero'          => $this->lockerSequence,
            'seccion'         => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual'   => $ocupado
                ? LockersConstants::ENUM_ESTADO_LOCKER[1]
                : LockersConstants::ENUM_ESTADO_LOCKER[0],
            'id_socio_actual' => $ocupado ? $idSocio : null,
        ]);
    }

    protected function crearAnualidad(array $attrs): Anualidad
    {
        return Anualidad::create(array_merge([
            'membresia_anterior'  => 1500.00,
            'incremento_anual'    => 100.00,
            'membresia_nueva'     => 1600.00,
            'descuento_membresia' => 1000.00,
            'descuento_extra'     => 0.00,
            'iva'                 => 0.00,
            'observaciones'       => 'Prueba automatizada',
            'estado_mem_f'        => 'MEN',
            'total'               => 18000.00,
        ], $attrs));
    }

    /**
     * Caso 1: Convivencia Anual + Mensual sin borrado indiscriminado por auto_delete.
     */
    public function test_caso_1_convivencia_anual_y_mensual_conserva_lockers_y_resguardos_no_anualizados(): void
    {
        $claveMem = 'T1-FAM';
        [$cuotaMemMen, $cuotaMemAnu] = $this->crearMembresiaYCuotas($claveMem);
        [$cuotaLocMen, $cuotaLocAnu] = $this->crearCuotasLocker();
        [$cuotaResMen] = $this->crearCuotasResguardo();

        $socio = $this->crearSocio('Caso1');
        SocioMembresia::create([
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'MEN',
        ]);

        $locker1 = $this->crearLocker($socio->id, true);
        $locker2 = $this->crearLocker($socio->id, true);

        // Todas con auto_delete = true (escenario heredado peligroso)
        $scMem = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaMemMen->id,
            'auto_delete' => true,
        ]);
        $scLoc1 = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaLocMen->id,
            'id_locker'   => $locker1->id_locker,
            'auto_delete' => true,
        ]);
        $scLoc2 = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaLocMen->id,
            'id_locker'   => $locker2->id_locker,
            'auto_delete' => true,
        ]);
        $scRes = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaResMen->id,
            'auto_delete' => true,
        ]);

        // Anualiza únicamente Membresía + Locker 1 (deja fuera Locker 2 y Resguardo)
        $anualidad = $this->crearAnualidad([
            'id_socio'              => $socio->id,
            'clave_mem_f'           => $claveMem,
            'fecha_inicio'          => '2027-01-01',
            'fecha_fin'             => '2027-12-01',
            'cuotas_fijas_eliminar' => [$scMem->id, $scLoc1->id],
        ]);

        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaMemAnu->id,
            'descripcion'  => $cuotaMemAnu->descripcion,
            'monto'        => $cuotaMemAnu->monto,
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaLocAnu->id,
            'id_locker'    => $locker1->id_locker,
            'descripcion'  => $cuotaLocAnu->descripcion,
            'monto'        => $cuotaLocAnu->monto,
        ]);

        $service = app(FacturacionService::class);
        $resultado = $service->facturar(fecha: '2027-01-01', chunkSize: 20);
        $this->assertTrue($resultado['success']);

        // Cuotas anualizadas eliminadas
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scMem->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLoc1->id]);

        // Locker 2 y Resguardo deben sobrevivir aunque auto_delete sea true
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scLoc2->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scRes->id, 'deleted_at' => null]);

        // Facturación del mes cobra Locker 2 y Resguardo, pero no Membresía ni Locker 1
        $this->assertDatabaseHas('estados_cuenta', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaResMen->id,
            'fecha'    => '2027-01-01',
        ]);
        $this->assertDatabaseMissing('estados_cuenta', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaMemMen->id,
            'fecha'    => '2027-01-01',
        ]);
    }

    /**
     * Caso 2: Salvaguarda automática contra doble cobro cuando auto_delete = false y cuotas_fijas_eliminar = null,
     * registrando advertencia en storage/logs/sistemas.log.
     */
    public function test_caso_2_salvaguarda_elimina_doble_cobro_con_auto_delete_false_y_loguea_en_sistemas(): void
    {
        $claveMem = 'T2-IND';
        [$cuotaMemMen, $cuotaMemAnu] = $this->crearMembresiaYCuotas($claveMem);
        [$cuotaLocMen, $cuotaLocAnu] = $this->crearCuotasLocker();

        $socio = $this->crearSocio('Caso2');
        SocioMembresia::create([
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'MEN',
        ]);
        $locker = $this->crearLocker($socio->id, true);

        // Cuotas asignadas con auto_delete = false
        $scMem = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaMemMen->id,
            'auto_delete' => false,
        ]);
        $scLoc = SocioCuota::create([
            'id_socio'    => $socio->id,
            'id_cuota'    => $cuotaLocMen->id,
            'id_locker'   => $locker->id_locker,
            'auto_delete' => false,
        ]);

        // Anualidad creada SIN seleccionar cuotas_fijas_eliminar
        $anualidad = $this->crearAnualidad([
            'id_socio'              => $socio->id,
            'clave_mem_f'           => $claveMem,
            'fecha_inicio'          => '2027-01-01',
            'fecha_fin'             => '2027-12-01',
            'cuotas_fijas_eliminar' => null,
        ]);

        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaMemAnu->id,
            'descripcion'  => $cuotaMemAnu->descripcion,
            'monto'        => $cuotaMemAnu->monto,
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaLocAnu->id,
            'id_locker'    => $locker->id_locker,
            'descripcion'  => $cuotaLocAnu->descripcion,
            'monto'        => $cuotaLocAnu->monto,
        ]);

        $logPath = storage_path('logs/sistemas.log');
        $offsetAntes = File::exists($logPath) ? File::size($logPath) : 0;

        $service = app(FacturacionService::class);
        $resultado = $service->facturar(fecha: '2027-01-01', chunkSize: 20);
        $this->assertTrue($resultado['success']);

        // Ambas cuotas fijas deben haberse eliminado por la salvaguarda
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scMem->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLoc->id]);

        // No debe haberse generado ningún cargo mensual en estados_cuenta
        $this->assertDatabaseMissing('estados_cuenta', [
            'id_socio' => $socio->id,
            'fecha'    => '2027-01-01',
        ]);

        // Confirmar registro explícito de activación de salvaguarda en sistemas.log
        $logNuevo = File::exists($logPath) ? substr(File::get($logPath), $offsetAntes) : '';
        $this->assertStringContainsString('Salvaguarda de anualidad activada', $logNuevo);
    }

    /**
     * Caso 3: Múltiples anualidades que inician o vencen en el mismo mes no son ignoradas por ->first().
     */
    public function test_caso_3_multiples_anualidades_en_mismo_mes_se_procesan_completas(): void
    {
        $claveA = 'T3-MEMA';
        $claveB = 'T3-MEMB';
        [$cuotaAMen, $cuotaAAnu] = $this->crearMembresiaYCuotas($claveA, 1200, 12000);
        [$cuotaBMen, $cuotaBAnu] = $this->crearMembresiaYCuotas($claveB, 1400, 14000);

        $socio = $this->crearSocio('Caso3');
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveA, 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveB, 'estado' => 'MEN']);

        $anualidadA = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveA,
            'fecha_inicio' => '2027-01-01',
            'fecha_fin'    => '2027-12-01',
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidadA->id,
            'id_cuota'     => $cuotaAAnu->id,
            'descripcion'  => $cuotaAAnu->descripcion,
            'monto'        => $cuotaAAnu->monto,
        ]);

        $anualidadB = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveB,
            'fecha_inicio' => '2027-01-15',
            'fecha_fin'    => '2027-12-15',
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidadB->id,
            'id_cuota'     => $cuotaBAnu->id,
            'descripcion'  => $cuotaBAnu->descripcion,
            'monto'        => $cuotaBAnu->monto,
        ]);

        $service = app(FacturacionService::class);

        // Inicio de ambas en Enero 2027
        $service->facturar(fecha: '2027-01-01', chunkSize: 20);
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => $claveA, 'estado' => 'ANU']);
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => $claveB, 'estado' => 'ANU']);

        // Vencimiento de ambas en Diciembre 2027 -> Facturación Enero 2028
        $service->facturar(fecha: '2028-01-01', chunkSize: 20);
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => $claveA, 'estado' => 'MEN']);
        $this->assertDatabaseHas('socios_membresias', ['id_socio' => $socio->id, 'clave_membresia' => $claveB, 'estado' => 'MEN']);
        $this->assertDatabaseHas('socios_cuotas', ['id_socio' => $socio->id, 'id_cuota' => $cuotaAMen->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('socios_cuotas', ['id_socio' => $socio->id, 'id_cuota' => $cuotaBMen->id, 'deleted_at' => null]);
    }

    /**
     * Casos 4 y 8: Vinculación de locker mensual con id_locker = null ANTES de eliminar cuotas fijas,
     * tanto vía FacturacionService (Caso 8) como vía activación inmediata en Anualidad::activar() (Caso 4).
     */
    public function test_casos_4_y_8_vinculacion_lockers_antes_de_eliminar_preserva_id_locker(): void
    {
        $claveMem = 'T4-IND';
        [$cuotaMemMen, $cuotaMemAnu] = $this->crearMembresiaYCuotas($claveMem);
        [$cuotaLocMen, $cuotaLocAnu] = $this->crearCuotasLocker();

        // Escenario Caso 8: FacturacionService::verificarCargosFijos
        $socioA = $this->crearSocio('Caso8');
        SocioMembresia::create(['id_socio' => $socioA->id, 'clave_membresia' => $claveMem, 'estado' => 'MEN']);
        $lockerA = $this->crearLocker($socioA->id, true);

        $scLocA = SocioCuota::create([
            'id_socio'    => $socioA->id,
            'id_cuota'    => $cuotaLocMen->id,
            'id_locker'   => $lockerA->id_locker,
            'auto_delete' => true,
        ]);

        $anualidadA = $this->crearAnualidad([
            'id_socio'              => $socioA->id,
            'clave_mem_f'           => $claveMem,
            'fecha_inicio'          => '2027-01-01',
            'fecha_fin'             => '2027-12-01',
            'cuotas_fijas_eliminar' => [$scLocA->id],
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidadA->id,
            'id_cuota'     => $cuotaMemAnu->id,
            'descripcion'  => $cuotaMemAnu->descripcion,
            'monto'        => $cuotaMemAnu->monto,
        ]);
        $detalleLocA = DetalleAnualidad::create([
            'id_anualidad' => $anualidadA->id,
            'id_cuota'     => $cuotaLocAnu->id,
            'id_locker'    => null,
            'descripcion'  => $cuotaLocAnu->descripcion,
            'monto'        => $cuotaLocAnu->monto,
        ]);

        $service = app(FacturacionService::class);
        $service->verificarCargosFijos($socioA->id, $anualidadA, null);

        $this->assertEquals($lockerA->id_locker, $detalleLocA->fresh()->id_locker);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLocA->id]);

        // Escenario Caso 4: Activación inmediata a mitad de mes vía Anualidad::activar()
        $socioB = $this->crearSocio('Caso4');
        SocioMembresia::create(['id_socio' => $socioB->id, 'clave_membresia' => $claveMem, 'estado' => 'MEN']);
        $lockerB = $this->crearLocker($socioB->id, true);

        $scMemB = SocioCuota::create([
            'id_socio'    => $socioB->id,
            'id_cuota'    => $cuotaMemMen->id,
            'auto_delete' => false,
        ]);
        $scLocB = SocioCuota::create([
            'id_socio'    => $socioB->id,
            'id_cuota'    => $cuotaLocMen->id,
            'id_locker'   => $lockerB->id_locker,
            'auto_delete' => false,
        ]);

        $anualidadB = $this->crearAnualidad([
            'id_socio'              => $socioB->id,
            'clave_mem_f'           => $claveMem,
            'fecha_inicio'          => '2026-05-01',
            'fecha_fin'             => '2027-04-30',
            'cuotas_fijas_eliminar' => null,
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidadB->id,
            'id_cuota'     => $cuotaMemAnu->id,
            'descripcion'  => $cuotaMemAnu->descripcion,
            'monto'        => $cuotaMemAnu->monto,
        ]);
        $detalleLocB = DetalleAnualidad::create([
            'id_anualidad' => $anualidadB->id,
            'id_cuota'     => $cuotaLocAnu->id,
            'id_locker'    => null,
            'descripcion'  => $cuotaLocAnu->descripcion,
            'monto'        => $cuotaLocAnu->monto,
        ]);

        $anualidadB->activar();

        $this->assertEquals($lockerB->id_locker, $detalleLocB->fresh()->id_locker);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socioB->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'ANU',
        ]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scMemB->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLocB->id]);
    }

    /**
     * Caso 5 (Anomalías reales Socios 34, 1006, 1026 y 6753):
     * - Cambio gerencial en BD (anualidades.clave_mem_f != socios_membresias) sincroniza y factura membresía real.
     * - Error de clave_mem_f frente al detalle y socios_membresias al activar se auto-corrige (Socio 1026).
     */
    public function test_caso_5_anomalias_gerenciales_sincronizan_y_facturan_membresia_real(): void
    {
        $claveVieja = 'T5-CCI';
        $claveReal = 'T5-CCF';
        [$cuotaViejaMen, $cuotaViejaAnu] = $this->crearMembresiaYCuotas($claveVieja, 1600, 16000);
        [$cuotaRealMen, $cuotaRealAnu] = $this->crearMembresiaYCuotas($claveReal, 2200, 22000);

        // Escenario Socio 34 / 1006 / 6753 al vencer anualidad 2026 en Enero 2027
        $socio34 = $this->crearSocio('Anomalia34');
        SocioMembresia::create([
            'id_socio'        => $socio34->id,
            'clave_membresia' => $claveReal,
            'estado'          => 'ANU',
        ]);

        $anualidad34 = $this->crearAnualidad([
            'id_socio'     => $socio34->id,
            'clave_mem_f'  => $claveVieja, // Desfasada tras cambio gerencial manual en BD
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin'    => '2026-12-01',
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad34->id,
            'id_cuota'     => $cuotaViejaAnu->id,
            'descripcion'  => $cuotaViejaAnu->descripcion,
            'monto'        => $cuotaViejaAnu->monto,
        ]);

        $logPath = storage_path('logs/sistemas.log');
        $offsetAntes = File::exists($logPath) ? File::size($logPath) : 0;

        $service = app(FacturacionService::class);
        $resultado = $service->facturar(fecha: '2027-01-01', chunkSize: 20);
        $this->assertTrue($resultado['success']);

        // clave_mem_f actualizada al valor real de socios_membresias y estado cambiado a MEN
        $this->assertEquals($claveReal, $anualidad34->fresh()->clave_mem_f);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio34->id,
            'clave_membresia' => $claveReal,
            'estado'          => 'MEN',
        ]);

        // Debe crear cuota y cargo mensual de la membresía REAL (T5-CCF), nunca de la anterior (T5-CCI)
        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio'   => $socio34->id,
            'id_cuota'   => $cuotaRealMen->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseMissing('socios_cuotas', [
            'id_socio' => $socio34->id,
            'id_cuota' => $cuotaViejaMen->id,
        ]);
        $this->assertDatabaseHas('estados_cuenta', [
            'id_socio' => $socio34->id,
            'id_cuota' => $cuotaRealMen->id,
            'fecha'    => '2027-01-01',
            'cargo'    => $cuotaRealMen->monto,
        ]);

        $logNuevo = File::exists($logPath) ? substr(File::get($logPath), $offsetAntes) : '';
        $this->assertStringContainsString('Anomalía resuelta al finalizar anualidad', $logNuevo);

        // Escenario Socio 1026 al activar: clave_mem_f errónea frente al detalle y socios_membresias
        $socio1026 = $this->crearSocio('Anomalia1026');
        SocioMembresia::create([
            'id_socio'        => $socio1026->id,
            'clave_membresia' => $claveReal,
            'estado'          => 'MEN',
        ]);

        $anualidad1026 = $this->crearAnualidad([
            'id_socio'     => $socio1026->id,
            'clave_mem_f'  => $claveVieja, // Errónea: dice T5-CCI
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2027-01-01',
            'fecha_fin'    => '2027-12-01',
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad1026->id,
            'id_cuota'     => $cuotaRealAnu->id, // Detalle coincide con T5-CCF
            'descripcion'  => $cuotaRealAnu->descripcion,
            'monto'        => $cuotaRealAnu->monto,
        ]);

        $anualidad1026->activar();

        $this->assertEquals($claveReal, $anualidad1026->fresh()->clave_mem_f);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio1026->id,
            'clave_membresia' => $claveReal,
            'estado'          => 'ANU',
        ]);
        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio'        => $socio1026->id,
            'clave_membresia' => $claveVieja,
        ]);
    }

    /**
     * Caso 5 (Comentario aprobado del usuario): si el socio fue dado de baja total (sin membresía activa ni ANU),
     * debe lanzar una excepción con mensaje técnico descriptivo para mostrarse en UI y registrar error en sistemas.log.
     */
    public function test_caso_5_socio_sin_membresia_activa_ni_anu_lanza_excepcion_descriptiva(): void
    {
        $claveMem = 'T5-BAJA';
        [, $cuotaAnu] = $this->crearMembresiaYCuotas($claveMem);

        $socio = $this->crearSocio('BajaTotal');
        SocioMembresia::create([
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'CAN',
        ]);

        $anualidad = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => 'T5-OTRA',
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin'    => '2026-12-01',
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaAnu->id,
            'descripcion'  => $cuotaAnu->descripcion,
            'monto'        => $cuotaAnu->monto,
        ]);

        $logPath = storage_path('logs/sistemas.log');
        $offsetAntes = File::exists($logPath) ? File::size($logPath) : 0;

        $service = app(FacturacionService::class);

        try {
            $service->desactivarAnualidad($socio->id, '2026-12-01', '2026-12-31');
            $this->fail('Se esperaba Exception descriptiva al no existir membresía activa ni en ANU.');
        } catch (Exception $e) {
            $this->assertStringContainsString("Socio {$socio->id}", $e->getMessage());
            $this->assertStringContainsString("anualidad #{$anualidad->id}", $e->getMessage());
            $this->assertStringContainsString("socios_membresias", $e->getMessage());
        }

        $logNuevo = File::exists($logPath) ? substr(File::get($logPath), $offsetAntes) : '';
        $this->assertStringContainsString("Socio {$socio->id}", $logNuevo);
    }

    /**
     * Caso 5 preventivo: SocioService sincroniza anualidades vigentes cuando cambia la membresía del socio.
     */
    public function test_caso_5_socio_service_sincroniza_anualidades_vigentes_en_cambios_de_membresia(): void
    {
        $claveOrig = 'T5-ORIG';
        $claveDest = 'T5-DEST';
        $this->crearMembresiaYCuotas($claveOrig);
        $this->crearMembresiaYCuotas($claveDest);

        $socioService = app(SocioService::class);

        // 1. Vía cambiarMembresia(): membresía en MEN con anualidad futura programada sí sincroniza
        $socio1 = $this->crearSocio('SyncCambio');
        SocioMembresia::create(['id_socio' => $socio1->id, 'clave_membresia' => $claveOrig, 'estado' => 'MEN']);
        $anualidad1 = $this->crearAnualidad([
            'id_socio'     => $socio1->id,
            'clave_mem_f'  => $claveOrig,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => now()->addMonth()->toDateString(),
            'fecha_fin'    => now()->addMonths(13)->toDateString(),
        ]);

        $socioService->cambiarMembresia($socio1, $claveOrig, $claveDest, $this->usuarioSistema->name);
        $this->assertEquals($claveDest, $anualidad1->fresh()->clave_mem_f);

        // 1b. Rechazo explícito al intentar cambiarMembresia() sobre membresía ya en 'ANU'
        $socioAnu = $this->crearSocio('BloqueaAnu');
        SocioMembresia::create(['id_socio' => $socioAnu->id, 'clave_membresia' => $claveOrig, 'estado' => 'ANU']);
        try {
            $socioService->cambiarMembresia($socioAnu, $claveOrig, $claveDest, $this->usuarioSistema->name);
            $this->fail('Debió rechazar el cambio de membresía cuando el estado actual es ANU.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString("estado 'ANU'", $e->getMessage());
        }

        // 2. Vía sincronizarMembresias()
        $socio2 = $this->crearSocio('SyncMulti');
        SocioMembresia::create(['id_socio' => $socio2->id, 'clave_membresia' => $claveOrig, 'estado' => 'MEN']);
        $anualidad2 = $this->crearAnualidad([
            'id_socio'     => $socio2->id,
            'clave_mem_f'  => $claveOrig,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin'    => now()->addYear()->toDateString(),
        ]);

        $socioService->sincronizarMembresias(
            $socio2,
            [$claveDest => 'ANU'],
            $this->usuarioSistema->name,
            'Cambio gerencial'
        );
        $this->assertEquals($claveDest, $anualidad2->fresh()->clave_mem_f);
    }

    /**
     * Caso 6: No desactivar membresía ni duplicar cuotas si coexiste otra anualidad vigente para el periodo actual.
     */
    public function test_caso_6_no_degrada_membresia_ni_duplica_cuotas_con_anualidad_vigente_solapada(): void
    {
        $claveMem = 'T6-FAM';
        [$cuotaMemMen, $cuotaMemAnu] = $this->crearMembresiaYCuotas($claveMem);
        [$cuotaLocMen, $cuotaLocAnu] = $this->crearCuotasLocker();
        [$cuotaResMen, $cuotaResAnu] = $this->crearCuotasResguardo();

        $socio = $this->crearSocio('Caso6');
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveMem, 'estado' => 'ANU']);
        $locker = $this->crearLocker($socio->id, true);

        // Anualidad A terminó en Dic 2026
        $anualidadA = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveMem,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin'    => '2026-12-01',
        ]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadA->id, 'id_cuota' => $cuotaMemAnu->id, 'descripcion' => $cuotaMemAnu->descripcion, 'monto' => $cuotaMemAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadA->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadA->id, 'id_cuota' => $cuotaResAnu->id, 'descripcion' => $cuotaResAnu->descripcion, 'monto' => $cuotaResAnu->monto]);

        // Anualidad B ya estaba vigente desde Dic 15, 2026 cubriendo todo 2027
        $anualidadB = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveMem,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2026-12-15',
            'fecha_fin'    => '2027-12-14',
        ]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadB->id, 'id_cuota' => $cuotaMemAnu->id, 'descripcion' => $cuotaMemAnu->descripcion, 'monto' => $cuotaMemAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadB->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadB->id, 'id_cuota' => $cuotaResAnu->id, 'descripcion' => $cuotaResAnu->descripcion, 'monto' => $cuotaResAnu->monto]);

        $service = app(FacturacionService::class);
        $service->facturar(fecha: '2027-01-01', chunkSize: 20);

        // Membresía se conserva en ANU y no se crean cargos fijos ni mensuales duplicados
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'ANU',
        ]);
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->count());
        $this->assertDatabaseMissing('estados_cuenta', ['id_socio' => $socio->id, 'fecha' => '2027-01-01']);
    }

    /**
     * Caso 7: Renovación parcial (deja fuera Membresía, Locker activo y 1 de 2 Resguardos),
     * omisión de locker dado de baja e idempotencia.
     */
    public function test_caso_7_renovacion_parcial_resguardos_locker_liberado_e_idempotencia(): void
    {
        $claveMem = 'T7-CGF';
        [$cuotaMemMen, $cuotaMemAnu] = $this->crearMembresiaYCuotas($claveMem);
        [$cuotaLocMen, $cuotaLocAnu] = $this->crearCuotasLocker();
        [$cuotaResMen, $cuotaResAnu] = $this->crearCuotasResguardo();

        $socio = $this->crearSocio('Caso7');
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveMem, 'estado' => 'ANU']);

        $locker1 = $this->crearLocker($socio->id, true);  // Renovado en 2027
        $locker2 = $this->crearLocker(null, false);       // Liberado durante 2026 (DISPONIBLE)
        $locker3 = $this->crearLocker($socio->id, true);  // No renovado en 2027 -> debe pasar a mensual

        // Anualidad 2026 que vence: Membresía + Locker 1 + Locker 2 + Locker 3 + 2 Resguardos
        $anualidadFin = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveMem,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin'    => '2026-12-01',
        ]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaMemAnu->id, 'descripcion' => $cuotaMemAnu->descripcion, 'monto' => $cuotaMemAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker1->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker2->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker3->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaResAnu->id, 'descripcion' => $cuotaResAnu->descripcion, 'monto' => $cuotaResAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadFin->id, 'id_cuota' => $cuotaResAnu->id, 'descripcion' => $cuotaResAnu->descripcion, 'monto' => $cuotaResAnu->monto]);

        // Anualidad 2027 PARCIAL: solo renueva Locker 1 + 1 Resguardo (no incluye Membresía ni Locker 3)
        $anualidadInicio = $this->crearAnualidad([
            'id_socio'     => $socio->id,
            'clave_mem_f'  => $claveMem,
            'estado_mem_f' => 'MEN',
            'fecha_inicio' => '2027-01-01',
            'fecha_fin'    => '2027-12-01',
        ]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadInicio->id, 'id_cuota' => $cuotaLocAnu->id, 'id_locker' => $locker1->id_locker, 'descripcion' => $cuotaLocAnu->descripcion, 'monto' => $cuotaLocAnu->monto]);
        DetalleAnualidad::create(['id_anualidad' => $anualidadInicio->id, 'id_cuota' => $cuotaResAnu->id, 'descripcion' => $cuotaResAnu->descripcion, 'monto' => $cuotaResAnu->monto]);

        $service = app(FacturacionService::class);
        $service->facturar(fecha: '2027-01-01', chunkSize: 20);

        // 1. Membresía pasó a MEN y creó 1 cuota mensual porque no fue renovada en la nueva anualidad
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'MEN',
        ]);
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaMemMen->id)->count());

        // 2. Locker 1 (renovado) NO pasa a mensual; Locker 2 (liberado) NO pasa a mensual; Locker 3 SÍ pasa a mensual
        $this->assertDatabaseMissing('socios_cuotas', ['id_socio' => $socio->id, 'id_locker' => $locker1->id_locker]);
        $this->assertDatabaseMissing('socios_cuotas', ['id_socio' => $socio->id, 'id_locker' => $locker2->id_locker]);
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_locker', $locker3->id_locker)->count());

        // 3. Resguardos: R_fin (2) - R_inicio (1) = exactamente 1 resguardo mensual creado
        $resguardosMensuales = SocioCuota::where('id_socio', $socio->id)
            ->whereNull('id_locker')
            ->whereHas('cuota', fn($q) => $q->where('tipo', 'like', '%RES%')->orWhere('descripcion', 'like', '%RESGUARDO%'))
            ->count();
        $this->assertEquals(1, $resguardosMensuales);

        // 4. Idempotencia: una segunda llamada a crearCargosNuevos no debe duplicar Membresía ni Locker 3
        $service->crearCargosNuevos($anualidadFin, $socio->id, true, [$locker1->id_locker], 1);
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaMemMen->id)->count());
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_locker', $locker3->id_locker)->count());
    }
}
