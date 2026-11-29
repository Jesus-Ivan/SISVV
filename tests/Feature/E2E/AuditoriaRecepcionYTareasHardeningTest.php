<?php

namespace Tests\Feature\E2E;

use App\Constants\LockersConstants;
use App\Livewire\Forms\SocioForm;
use App\Livewire\Recepcion\SociosEditar;
use App\Livewire\Sistemas\Recepcion\Cuotas;
use App\Livewire\Sistemas\Recepcion\ListaSocios;
use App\Livewire\Sistemas\Recepcion\TareasProgramadas;
use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\DetalleAnualidad;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\AuditoriaService;
use App\Services\FacturacionService;
use App\Services\IntegranteService;
use App\Services\LockerService;
use App\Services\SocioService;
use App\Services\TareaProgramadaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;
use LogicException;
use Tests\TestCase;

class AuditoriaRecepcionYTareasHardeningTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioSistemas;
    protected User $usuarioMultiDepto;
    protected int $lockerSeq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioSistemas = User::factory()->create([
            'name'  => 'Sistemas Hardening',
            'email' => 'sis.hardening.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->usuarioSistemas->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_SISTEMAS,
        ]);

        $this->usuarioMultiDepto = User::factory()->create([
            'name'  => 'Operador MultiDepto',
            'email' => 'multi.' . uniqid() . '@vistaverde.test',
        ]);
        UserPermisos::create([
            'id_user'            => $this->usuarioMultiDepto->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_SISTEMAS,
        ]);
        UserPermisos::create([
            'id_user'            => $this->usuarioMultiDepto->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_RECEPCION,
        ]);

        $this->actingAs($this->usuarioSistemas);
        $this->lockerSeq = 50000;
    }

    protected function crearSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre'         => 'Socio',
            'apellido_p'     => 'Hardening',
            'apellido_m'     => 'Prueba',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'hardening.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ], $overrides));
    }

    protected function siguienteNumeroLocker(): int
    {
        do {
            $this->lockerSeq++;
            if ($this->lockerSeq > 65000) {
                $this->lockerSeq = 40000;
            }
        } while (Locker::where('numero', $this->lockerSeq)->exists());

        return $this->lockerSeq;
    }

    // =========================================================================
    // P0.1: SINCRONIZACIÓN MEMBRESÍA <-> CUOTA Y REGISTRO SIN ->filter()
    // =========================================================================

    public function test_p01_resolver_cuota_recurrente_excluye_anu_y_no_duplica_socios_cuotas(): void
    {
        $claveSoloAnu = 'H-ANU-' . substr(uniqid(), -4);
        Membresias::create(['clave' => $claveSoloAnu, 'descripcion' => 'INDIVIDUAL SOLO ANUAL']);
        Cuota::create([
            'clave_membresia' => $claveSoloAnu,
            'tipo'            => 'ANU',
            'descripcion'     => 'Anualidad Exclusiva',
            'monto'           => 28000.00,
        ]);

        $claveMixta = 'H-MIX-' . substr(uniqid(), -4);
        Membresias::create(['clave' => $claveMixta, 'descripcion' => 'INDIVIDUAL MIXTA']);
        Cuota::create([
            'clave_membresia' => $claveMixta,
            'tipo'            => 'ANU',
            'descripcion'     => 'Anualidad Mixta',
            'monto'           => 20000.00,
        ]);
        $cuotaMen = Cuota::create([
            'clave_membresia' => $claveMixta,
            'tipo'            => 'MEN',
            'descripcion'     => 'Mensualidad Mixta',
            'monto'           => 1500.00,
        ]);
        $cuotaIna = Cuota::create([
            'clave_membresia' => $claveMixta,
            'tipo'            => 'INA',
            'descripcion'     => 'Inactiva Mixta',
            'monto'           => 500.00,
        ]);

        $socio = $this->crearSocio();
        $socioService = app(SocioService::class);

        // Nunca debe seleccionar una cuota %ANU% como cuota mensual recurrente
        $this->assertNull($socioService->resolverCuotaRecurrenteParaMembresia($claveSoloAnu, 'MEN'));
        $this->assertNull($socioService->resolverCuotaRecurrenteParaMembresia($claveMixta, 'ANU'));

        // crearCuotaMembresia debe consolidar por clave_membresia y evitar duplicados MEN + INA
        $sc1 = $socioService->crearCuotaMembresia($socio->id, $cuotaMen->id);
        $sc2 = $socioService->crearCuotaMembresia($socio->id, $cuotaIna->id);

        $this->assertEquals($sc1->id, $sc2->id);
        $this->assertEquals($cuotaIna->id, $sc2->id_cuota);
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->count());
    }

    public function test_p01_registrar_socio_soporta_membresias_sin_cuota_men_y_audita_alta_socio(): void
    {
        $claveFam = 'H-FAM-' . substr(uniqid(), -4);
        $claveSinCuota = 'H-SIN-' . substr(uniqid(), -4);

        Membresias::create(['clave' => $claveFam, 'descripcion' => 'FAMILIAR REGISTRO']);
        Membresias::create(['clave' => $claveSinCuota, 'descripcion' => 'EVENTUAL SIN MEN']);

        $cuotaFam = Cuota::create([
            'clave_membresia' => $claveFam,
            'tipo'            => 'MEN',
            'descripcion'     => 'Cuota Familiar Registro',
            'monto'           => 2500.00,
        ]);

        $socioService = app(SocioService::class);
        $socio = $socioService->registrarSocio(
            [
                'nombre'         => 'Nuevo',
                'apellido_p'     => 'Socio',
                'apellido_m'     => 'Integral',
                'fecha_registro' => now()->toDateString(),
                'correo1'        => 'nuevo.' . uniqid() . '@vistaverde.test',
            ],
            [$claveFam, $claveSinCuota],
            [
                [
                    'nombre_integrante'     => 'Hijo',
                    'apellido_p_integrante' => 'Nuevo',
                    'apellido_m_integrante' => 'Integral',
                    'parentesco'            => 'Hijo',
                ],
            ],
            $this->usuarioSistemas->name
        );

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveFam,
            'estado'          => 'MEN',
        ]);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveSinCuota,
            'estado'          => 'MEN',
        ]);
        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaFam->id,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ALTA_SOCIO,
            'id_socio'        => $socio->id,
        ]);
    }

    // =========================================================================
    // P0.2: BLOQUEO DE DUPLICACIÓN, CREACIÓN FANTASMA, ANU Y REEMPLAZO 1-A-1
    // =========================================================================

    public function test_p02_protege_anu_impide_duplicados_y_emite_cambio_tipo_en_reemplazo_1a1(): void
    {
        $claveInd = 'H2-IND-' . substr(uniqid(), -3);
        $claveFam = 'H2-FAM-' . substr(uniqid(), -3);
        $claveExtra = 'H2-EXT-' . substr(uniqid(), -3);

        Membresias::create(['clave' => $claveInd, 'descripcion' => 'INDIVIDUAL P02']);
        Membresias::create(['clave' => $claveFam, 'descripcion' => 'FAMILIAR P02']);
        Membresias::create(['clave' => $claveExtra, 'descripcion' => 'FAMILIAR EXTRA P02']);

        Cuota::create(['clave_membresia' => $claveInd, 'tipo' => 'MEN', 'descripcion' => 'Ind P02', 'monto' => 1200]);
        Cuota::create(['clave_membresia' => $claveFam, 'tipo' => 'MEN', 'descripcion' => 'Fam P02', 'monto' => 2200]);
        Cuota::create(['clave_membresia' => $claveExtra, 'tipo' => 'ANU', 'descripcion' => 'Ext Anu P02', 'monto' => 22000]);

        $socioService = app(SocioService::class);
        $socio = $this->crearSocio();

        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveInd, 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveExtra, 'estado' => 'ANU']);

        // 1. Asignar membresía ya activa debe fallar
        try {
            $socioService->asignarMembresia($socio, $claveInd, 'MEN', $this->usuarioSistemas->name);
            $this->fail('Debió impedir asignar una membresía ya activa.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya cuenta con la membresía activa', $e->getMessage());
        }

        // 2. Baja de membresía en ANU debe fallar
        try {
            $socioService->bajaMembresia($socio, $claveExtra, 'Intento sobre ANU', $this->usuarioSistemas->name);
            $this->fail('Debió impedir dar de baja una membresía en ANU.');
        } catch (LogicException $e) {
            $this->assertStringContainsString("estado 'ANU'", $e->getMessage());
        }

        // 3. Reemplazo 1-a-1 vía sincronizarMembresias (estilo SociosEditar con clave en CAN + nueva en MEN)
        // Debe además sincronizar anualidades futuras programadas de la clave reemplazada
        $anualidadFutura = Anualidad::create([
            'id_socio'            => $socio->id,
            'fecha_inicio'        => now()->addMonth()->toDateString(),
            'fecha_fin'           => now()->addMonths(13)->toDateString(),
            'clave_mem_f'         => $claveInd,
            'estado_mem_f'        => 'MEN',
            'membresia_anterior'  => 1200,
            'incremento_anual'    => 0,
            'membresia_nueva'     => 1200,
            'descuento_membresia' => 0,
            'descuento_extra'     => 0,
            'iva'                 => 0,
            'total'               => 12000,
        ]);

        $socioService->sincronizarMembresias(
            $socio,
            [
                $claveInd   => 'CAN',
                $claveFam   => 'MEN',
                $claveExtra => 'ANU',
            ],
            $this->usuarioSistemas->name,
            'Upgrade 1-a-1 desde edición'
        );

        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveInd,
        ]);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveFam,
            'estado'          => 'MEN',
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
            'id_socio'        => $socio->id,
        ]);
        $this->assertEquals(
            0,
            MovimientoAuditoria::where('id_socio', $socio->id)
                ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_MEMBRESIA)
                ->count()
        );
        $this->assertEquals($claveFam, $anualidadFutura->fresh()->clave_mem_f);
    }

    // =========================================================================
    // P0.3: LOCKER SERVICE NULL-SAFE SIN HISTORIAL Y TRUNCAMIENTO DE USUARIO
    // =========================================================================

    public function test_p03_locker_service_soporta_baja_y_transferencia_sin_historial_y_usuario_largo(): void
    {
        $socio = $this->crearSocio();
        $integrante = IntegrantesSocio::create([
            'id_socio'              => $socio->id,
            'nombre_integrante'     => 'Carlos',
            'apellido_p_integrante' => 'Locker',
            'parentesco'            => 'Hijo',
        ]);

        $locker1 = Locker::create([
            'numero'               => $this->siguienteNumeroLocker(),
            'seccion'              => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual'        => LockersConstants::ENUM_ESTADO_LOCKER[1],
            'id_socio_actual'      => $socio->id,
            'id_integrante_actual' => $integrante->id,
        ]);
        $locker2 = Locker::create([
            'numero'        => $this->siguienteNumeroLocker(),
            'seccion'       => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[0],
        ]);

        // Sin ningún registro en historial_asignacion_locker y actor > 255 caracteres
        $actorLargo = str_repeat('UsuarioMuyLargoSistema_', 14);
        $lockerService = app(LockerService::class);

        $lockerService->removerIntegrante($locker1->id_locker, $actorLargo, 'Motivo cascada sin historial');
        $this->assertNull($locker1->fresh()->id_integrante_actual);

        $lockerService->transferirLocker($locker1->id_locker, $locker2->id_locker, $actorLargo, 'Transferencia sin historial');
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $locker1->fresh()->estado_actual);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[1], $locker2->fresh()->estado_actual);

        $lockerService->bajaLocker($locker2->id_locker, $actorLargo, 'Baja sin historial');
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $locker2->fresh()->estado_actual);

        $mov = MovimientoAuditoria::where('entidad_tipo', 'Locker')
            ->where('entidad_id', (string) $locker2->id_locker)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_LOCKER)
            ->latest('id')
            ->first();
        $this->assertNotNull($mov);
        $this->assertLessThanOrEqual(255, mb_strlen($mov->usuario_nombre));

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REMOCION_INTEGRANTE_LOCKER,
            'id_socio'        => $socio->id,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_TRANSFERENCIA_LOCKER,
            'id_socio'        => $socio->id,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_LOCKER,
            'id_socio'        => $socio->id,
        ]);
    }

    // =========================================================================
    // P1.1: CASCADAS DIFERENCIADAS BAJA TEMPORAL vs BAJA DEFINITIVA Y REACTIVAR
    // =========================================================================

    public function test_p11_baja_temporal_elimina_todas_cuotas_y_baja_definitiva_conserva_mem_integrantes_y_no_locker(): void
    {
        $claveMem = 'P11-F-' . substr(uniqid(), -3);
        Membresias::create(['clave' => $claveMem, 'descripcion' => 'FAMILIAR P11']);
        $cuotaMem = Cuota::create(['clave_membresia' => $claveMem, 'tipo' => 'MEN', 'descripcion' => 'Mem P11', 'monto' => 2000]);
        $cuotaLocker = Cuota::create(['clave_membresia' => null, 'tipo' => 'LOC_MEN', 'descripcion' => 'Renta Locker P11', 'monto' => 300]);
        $cuotaResguardo = Cuota::create(['clave_membresia' => null, 'tipo' => 'FIJA', 'descripcion' => 'Resguardo Carrito P11', 'monto' => 450]);

        $socioService = app(SocioService::class);

        // Escenario A: BAJA TEMPORAL -> elimina TODAS las cuotas fijas (membresía, locker y resguardo)
        $socioTemp = $this->crearSocio(['nombre' => 'Temporal']);
        SocioMembresia::create(['id_socio' => $socioTemp->id, 'clave_membresia' => $claveMem, 'estado' => 'MEN']);
        SocioCuota::create(['id_socio' => $socioTemp->id, 'id_cuota' => $cuotaMem->id]);
        SocioCuota::create(['id_socio' => $socioTemp->id, 'id_cuota' => $cuotaResguardo->id]);

        $socioService->bajaTemporal($socioTemp, 'Baja temporal completa');
        $this->assertEquals(0, SocioCuota::where('id_socio', $socioTemp->id)->count());

        // Escenario B: BAJA DEFINITIVA -> conserva membresías, integrantes, cuotas de membresía y adicionales no-locker;
        // libera casilleros y elimina únicamente cuotas de locker (con y sin id_locker) + soft delete al Socio
        $socioDef = $this->crearSocio(['nombre' => 'Definitiva']);
        SocioMembresia::create(['id_socio' => $socioDef->id, 'clave_membresia' => $claveMem, 'estado' => 'INA']);
        $integranteDef = IntegrantesSocio::create([
            'id_socio'              => $socioDef->id,
            'nombre_integrante'     => 'Beneficiario',
            'apellido_p_integrante' => 'Conservado',
            'parentesco'            => 'Cónyuge',
        ]);
        $lockerDef = Locker::create([
            'numero'          => $this->siguienteNumeroLocker(),
            'seccion'         => LockersConstants::ENUM_SECCION_LOCKER['DAMAS'],
            'estado_actual'   => LockersConstants::ENUM_ESTADO_LOCKER[1],
            'id_socio_actual' => $socioDef->id,
        ]);

        $scMemDef = SocioCuota::create(['id_socio' => $socioDef->id, 'id_cuota' => $cuotaMem->id]);
        $scResDef = SocioCuota::create(['id_socio' => $socioDef->id, 'id_cuota' => $cuotaResguardo->id]);
        $scLocConId = SocioCuota::create(['id_socio' => $socioDef->id, 'id_cuota' => $cuotaLocker->id, 'id_locker' => $lockerDef->id_locker]);
        $scLocSinId = SocioCuota::create(['id_socio' => $socioDef->id, 'id_cuota' => $cuotaLocker->id, 'id_locker' => null]);

        $socioService->bajaDefinitiva($socioDef, 'Renuncia definitiva');

        $this->assertSoftDeleted('socios', ['id' => $socioDef->id]);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socioDef->id,
            'clave_membresia' => $claveMem,
            'estado'          => 'INA',
        ]);
        $this->assertDatabaseHas('integrantes_socios', [
            'id'         => $integranteDef->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scMemDef->id, 'deleted_at' => null]);
        $this->assertDatabaseHas('socios_cuotas', ['id' => $scResDef->id, 'deleted_at' => null]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLocConId->id]);
        $this->assertSoftDeleted('socios_cuotas', ['id' => $scLocSinId->id]);
        $this->assertEquals(LockersConstants::ENUM_ESTADO_LOCKER[0], $lockerDef->fresh()->estado_actual);
    }

    public function test_p11_reactivar_protege_estados_anu_e_ina_y_bloquea_socio_activo(): void
    {
        $claveAnu = 'P11-A-' . substr(uniqid(), -3);
        $claveIna = 'P11-I-' . substr(uniqid(), -3);
        $claveCan = 'P11-C-' . substr(uniqid(), -3);

        Membresias::create(['clave' => $claveAnu, 'descripcion' => 'FAMILIAR ANU']);
        Membresias::create(['clave' => $claveIna, 'descripcion' => 'FAMILIAR INA']);
        Membresias::create(['clave' => $claveCan, 'descripcion' => 'FAMILIAR CAN']);

        Cuota::create(['clave_membresia' => $claveAnu, 'tipo' => 'MEN', 'descripcion' => 'Men Anu', 'monto' => 1000]);
        $cuotaIna = Cuota::create(['clave_membresia' => $claveIna, 'tipo' => 'INA', 'descripcion' => 'Ina', 'monto' => 400]);
        $cuotaCan = Cuota::create(['clave_membresia' => $claveCan, 'tipo' => 'MEN', 'descripcion' => 'Can Men', 'monto' => 1200]);

        $socio = $this->crearSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveAnu, 'estado' => 'ANU']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveIna, 'estado' => 'INA']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveCan, 'estado' => 'CAN']);

        $socioService = app(SocioService::class);
        $socioService->reactivar($socio, [], $this->usuarioSistemas->name, 'Reactivación selectiva');

        $this->assertEquals('ANU', SocioMembresia::where('id_socio', $socio->id)->where('clave_membresia', $claveAnu)->value('estado'));
        $this->assertEquals('INA', SocioMembresia::where('id_socio', $socio->id)->where('clave_membresia', $claveIna)->value('estado'));
        $this->assertEquals('MEN', SocioMembresia::where('id_socio', $socio->id)->where('clave_membresia', $claveCan)->value('estado'));

        // La membresía ANU no debe tener cuota mensual; INA y CAN->MEN sí
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaIna->id)->count());
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaCan->id)->count());
        $this->assertEquals(2, SocioCuota::where('id_socio', $socio->id)->count());

        // Volver a reactivar cuando ya está activo y sin CAN debe lanzar LogicException
        $this->expectException(LogicException::class);
        $socioService->reactivar($socio, [], $this->usuarioSistemas->name);
    }

    // =========================================================================
    // P1.2: CAMBIO_ESTADO_MEMBRESIA (MEN <-> INA) Y disponible_tareas_programas
    // =========================================================================

    public function test_p12_cambio_estado_membresia_men_ina_y_filtro_disponible_tareas_programas(): void
    {
        $this->assertTrue(Schema::hasColumn('membresias', 'disponible_tareas_programas'));

        $claveGerencial = 'P12-GER-' . substr(uniqid(), -2);
        $claveOculta = 'P12-OCU-' . substr(uniqid(), -2);

        Membresias::create([
            'clave'                       => $claveGerencial,
            'descripcion'                 => 'MEMBRESIA GERENCIAL P12',
            'disponible'                  => false,
            'disponible_tareas_programas' => true,
        ]);
        Membresias::create([
            'clave'                       => $claveOculta,
            'descripcion'                 => 'MEMBRESIA OBSOLETA P12',
            'disponible'                  => false,
            'disponible_tareas_programas' => false,
        ]);

        $cuotaMen = Cuota::create(['clave_membresia' => $claveGerencial, 'tipo' => 'MEN', 'descripcion' => 'Ger MEN', 'monto' => 1500]);
        $cuotaIna = Cuota::create(['clave_membresia' => $claveGerencial, 'tipo' => 'INA', 'descripcion' => 'Ger INA', 'monto' => 450]);

        $socio = $this->crearSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveGerencial, 'estado' => 'MEN']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaMen->id]);

        // UI debe incluir la membresía con disponible_tareas_programas = true aunque disponible = false
        $component = Livewire::actingAs($this->usuarioSistemas)
            ->test(TareasProgramadas::class)
            ->set('momento_ejecucion', TareaProgramada::MOMENTO_PRE_FACTURACION)
            ->set('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA)
            ->set('id_socio', $socio->id)
            ->set('clave_membresia', $claveGerencial)
            ->set('nuevo_estado_membresia', 'INA')
            ->set('motivo', 'Pase temporal a INA por viaje');

        $clavesCatalogo = $component->instance()->catalogoMembresias->pluck('clave')->toArray();
        $this->assertContains($claveGerencial, $clavesCatalogo);
        $this->assertNotContains($claveOculta, $clavesCatalogo);

        $component->call('programar')->assertHasNoErrors();

        $tarea = TareaProgramada::where('tipo_tarea', TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA)
            ->latest('id')
            ->first();
        $this->assertNotNull($tarea);

        app(TareaProgramadaService::class)->ejecutarTarea($tarea);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio'        => $socio->id,
            'clave_membresia' => $claveGerencial,
            'estado'          => 'INA',
        ]);
        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio'   => $socio->id,
            'id_cuota'   => $cuotaIna->id,
            'deleted_at' => null,
        ]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_ESTADO_MEMBRESIA,
            'id_socio'        => $socio->id,
            'descripcion'     => 'Pase temporal a INA por viaje',
        ]);
    }

    // =========================================================================
    // P1.3: CUPO DE INTEGRANTES EN SocioForm Y REACTIVACION_INTEGRANTE -> FACTURACIÓN
    // =========================================================================

    public function test_p13_cupo_integrantes_en_socio_form_y_reactivacion_programada_en_facturacion(): void
    {
        $claveInd = 'P13-IND-' . substr(uniqid(), -2);
        Membresias::create(['clave' => $claveInd, 'descripcion' => 'INDIVIDUAL P13']);
        Cuota::create(['clave_membresia' => $claveInd, 'tipo' => 'MEN', 'descripcion' => 'Ind P13', 'monto' => 1100]);

        $socio = $this->crearSocio(['nombre' => 'SoloInd']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveInd, 'estado' => 'MEN']);

        // 1. SocioForm::registerIntegrante() bloquea registro sobre Individual única
        $livewireEditar = Livewire::actingAs($this->usuarioSistemas)
            ->test(SociosEditar::class, ['socio' => $socio, 'permisos' => null]);

        $form = $livewireEditar->instance()->form;
        $form->nombre_integrante = 'Bloqueado';
        $form->apellido_p_integrante = 'Formulario';
        $form->apellido_m_integrante = 'Test';
        $form->parentesco = 'Hijo';

        try {
            $form->registerIntegrante();
            $this->fail('SocioForm debió bloquear el alta de integrante con membresía Individual única.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('INDIVIDUAL', $e->getMessage());
        }

        // También verificar flujo completo de acción Livewire en SociosEditar sin persistir integrante
        $livewireEditar
            ->set('form.nombre_integrante', 'BloqueadoUI')
            ->set('form.apellido_p_integrante', 'Formulario')
            ->set('form.apellido_m_integrante', 'Test')
            ->set('form.parentesco', 'Hijo')
            ->call('registrarIntegrante');
        $this->assertEquals(0, IntegrantesSocio::where('id_socio', $socio->id)->count());

        // 2. IntegranteService directo sigue abierto para excepciones gerenciales (Acuerdo Q3)
        $integrante = IntegrantesSocio::create([
            'id_socio'              => $socio->id,
            'nombre_integrante'     => 'Excepcion',
            'apellido_p_integrante' => 'Gerencial',
            'parentesco'            => 'Hijo',
        ]);
        $integrante->delete();

        $reactivadoDirecto = app(IntegranteService::class)->reactivar($integrante, 'Gerente');
        $this->assertNull($reactivadoDirecto->deleted_at);

        // Volver a dar de baja para probar rechazo en tarea programada pre-facturación
        $integrante->delete();

        // Insertar tarea pendiente directamente (p.ej. agendada cuando tenía Familiar y luego bajó a Individual)
        $tarea = TareaProgramada::create([
            'tipo_tarea'         => TareaProgramada::TIPO_REACTIVACION_INTEGRANTE,
            'momento_ejecucion'  => TareaProgramada::MOMENTO_PRE_FACTURACION,
            'fecha_programada'   => now()->subMinute(),
            'payload'            => ['id_integrante' => $integrante->id, 'id_socio' => $socio->id],
            'estado'             => TareaProgramada::ESTADO_PENDIENTE,
            'intentos'           => 0,
            'id_usuario_creador' => $this->usuarioSistemas->id,
        ]);

        $logPath = storage_path('logs/sistemas.log');
        $offsetAntes = File::exists($logPath) ? File::size($logPath) : 0;

        $resultado = app(FacturacionService::class)->facturar(now());

        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $tarea->fresh()->estado);
        $this->assertNotEmpty($resultado['errores']);
        $this->assertTrue(
            collect($resultado['errores'])->contains(
                fn($err) => str_contains($err, "Tarea pre-facturación #{$tarea->id}") && str_contains($err, 'INDIVIDUAL')
            ),
            'La incidencia de REACTIVACION_INTEGRANTE debe propagarse al panel de Facturación Mensual.'
        );

        $logNuevo = File::exists($logPath) ? substr(File::get($logPath), $offsetAntes) : '';
        $this->assertStringContainsString('Reactivación de integrante rechazada por configuración de membresías', $logNuevo);
    }

    // =========================================================================
    // P2: LIVEWIRE REFERER, id_usuario_creador, ListaSocios Y AUDITORÍA INTEGRAL
    // =========================================================================

    public function test_p2_auditoria_livewire_referer_creador_lista_socios_catalogo_y_anualidades(): void
    {
        $auditoriaService = app(AuditoriaService::class);
        $socio = $this->crearSocio();

        // 1. Livewire /livewire/update con Referer /recepcion/... debe atribuir DEPTO_RECEPCION incluso para usuario MultiDepto (SIS + RECEP)
        $this->actingAs($this->usuarioMultiDepto);
        $requestPrevio = app('request');
        $fakeRequest = Request::create('/livewire/update', 'POST');
        $fakeRequest->headers->set('referer', 'http://localhost/recepcion/socios/editar/' . $socio->id);
        app()->instance('request', $fakeRequest);

        try {
            $movReferer = $auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_ESTADO_MEMBRESIA,
                entidadTipo: 'Socio',
                entidadId: $socio->id,
                idSocio: $socio->id,
                descripcion: 'Prueba departamento vía Referer'
            );
            $this->assertEquals(MovimientoAuditoria::DEPTO_RECEPCION, $movReferer->departamento);
        } finally {
            app()->instance('request', $requestPrevio);
        }

        // 2. Tarea programada sin sesión activa propaga id_usuario_creador y DEPTO_SISTEMAS ('SIS')
        auth()->logout();
        $tareaFirma = TareaProgramada::create([
            'tipo_tarea'         => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion'  => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'   => now()->subMinute(),
            'payload'            => ['id_socio' => $socio->id, 'habilitar' => true],
            'estado'             => TareaProgramada::ESTADO_PENDIENTE,
            'intentos'           => 0,
            'id_usuario_creador' => $this->usuarioSistemas->id,
        ]);
        app(TareaProgramadaService::class)->ejecutarTarea($tareaFirma);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            'id_socio'        => $socio->id,
            'id_usuario'      => $this->usuarioSistemas->id,
            'departamento'    => MovimientoAuditoria::DEPTO_SISTEMAS,
            'origen'          => MovimientoAuditoria::ORIGEN_PROGRAMADO,
        ]);

        // 3. ListaSocios::restoreSocio() no invierte $actor y $motivo
        $this->actingAs($this->usuarioSistemas);
        $socio->delete();
        (new ListaSocios())->restoreSocio($socio->id);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio'        => $socio->id,
            'usuario_nombre'  => $this->usuarioSistemas->name,
            'descripcion'     => 'Reactivación desde lista de socios',
        ]);

        // 4. Edición de catálogo de cuotas (descripción y tipo) emite ACTUALIZACION_CUOTA_CATALOGO
        $cuota = Cuota::create(['descripcion' => 'Catálogo Original', 'tipo' => 'FIJA', 'monto' => 300]);
        Livewire::actingAs($this->usuarioSistemas)
            ->test(Cuotas::class)
            ->call('editCuota', $cuota->id)
            ->set('editar_descripcion', 'Catálogo Actualizado')
            ->set('editar_tipo', 'MEN')
            ->call('confirmarEdit')
            ->assertHasNoErrors();

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTUALIZACION_CUOTA_CATALOGO,
            'entidad_id'      => $cuota->id,
        ]);

        // 5. Activación y desactivación de anualidad emiten AUDITORÍA propia
        $claveAnu = 'P2-AN-' . substr(uniqid(), -3);
        Membresias::create(['clave' => $claveAnu, 'descripcion' => 'FAMILIAR P2 ANU']);
        $cuotaAnu = Cuota::create(['clave_membresia' => $claveAnu, 'tipo' => 'ANU', 'descripcion' => 'Anu P2', 'monto' => 18000]);
        Cuota::create(['clave_membresia' => $claveAnu, 'tipo' => 'MEN', 'descripcion' => 'Men P2', 'monto' => 1800]);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => $claveAnu, 'estado' => 'MEN']);

        $anualidad = Anualidad::create([
            'id_socio'            => $socio->id,
            'fecha_inicio'        => now()->subMonths(12)->startOfMonth()->toDateString(),
            'fecha_fin'           => now()->subMonth()->endOfMonth()->toDateString(),
            'clave_mem_f'         => $claveAnu,
            'estado_mem_f'        => 'MEN',
            'membresia_anterior'  => 1800,
            'incremento_anual'    => 0,
            'membresia_nueva'     => 1800,
            'descuento_membresia' => 0,
            'descuento_extra'     => 0,
            'iva'                 => 0,
            'total'               => 18000,
        ]);
        DetalleAnualidad::create([
            'id_anualidad' => $anualidad->id,
            'id_cuota'     => $cuotaAnu->id,
            'descripcion'  => 'Anu P2',
            'monto'        => 18000,
        ]);

        $anualidad->activar();
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTIVACION_ANUALIDAD,
            'entidad_id'      => $anualidad->id,
            'id_socio'        => $socio->id,
        ]);

        app(FacturacionService::class)->desactivarAnualidades(
            $socio->id,
            now()->subMonth()->startOfMonth()->toDateString(),
            now()->subMonth()->endOfMonth()->toDateString()
        );
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_DESACTIVACION_ANUALIDAD,
            'entidad_id'      => $anualidad->id,
            'id_socio'        => $socio->id,
        ]);
    }
}
