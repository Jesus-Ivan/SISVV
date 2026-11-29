<?php

namespace Tests\Feature\Auditoria;

use App\Constants\LockersConstants;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\HistorialAsignacionLocker;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Recibo;
use App\Models\SaldoFavor;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\AuditoriaService;
use App\Services\CuotaService;
use App\Services\IntegranteService;
use App\Services\LockerService;
use App\Services\ReciboService;
use App\Services\SocioService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Mockery;
use Tests\TestCase;

class Milestone2InvariantsStressTest extends TestCase
{
    use DatabaseTransactions;

    protected User $adminUser;

    protected function setUp(): void
    {
        parent::setUp();

        $this->adminUser = User::factory()->create([
            'name' => 'Auditor Challenger',
            'email' => 'challenger.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->adminUser->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->actingAs($this->adminUser);
    }

    protected function createTestSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Test',
            'apellido_p' => 'Challenger',
            'apellido_m' => 'Invariant',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'challenger.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // SECTION 1: DATABASE AUDIT RECORDS SNAPSHOT & FIELD VERIFICATION
    // =========================================================================

    public function test_audit_socio_baja_temporal_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        $socioService->bajaTemporal($socio, 'Baja temporal stress test', $this->adminUser->name);

        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals('MANUAL', $audit->origen);
        $this->assertEquals('Socio', $audit->entidad_tipo);
        $this->assertEquals($socio->id, $audit->entidad_id);
        $this->assertEquals($socio->id, $audit->id_socio);
        $this->assertIsArray($audit->datos_anteriores);
        $this->assertIsArray($audit->datos_nuevos);
        $this->assertEquals('CAN', $audit->datos_nuevos['estado']);
    }

    public function test_audit_socio_reactivar_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'CAN']);

        $socioService->reactivar($socio, ['IND'], $this->adminUser->name);

        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_REACTIVACION_SOCIO)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals('MANUAL', $audit->origen);
        $this->assertEquals('Socio', $audit->entidad_tipo);
        $this->assertEquals('MEN', $audit->datos_nuevos['estado']);
        $this->assertNull($audit->datos_nuevos['deleted_at']);
    }

    public function test_audit_socio_cambiar_membresia_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        $socioService->cambiarMembresia($socio, 'IND', 'FAM', $this->adminUser->name);

        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertEquals('MANUAL', $audit->origen);
        $this->assertEquals('IND', $audit->datos_anteriores['clave_membresia']);
        $this->assertEquals('FAM', $audit->datos_nuevos['clave_membresia']);
    }

    public function test_audit_socio_asignar_y_baja_membresia_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio();

        // Sembrar membresía base activa para que 'ALB' sea una membresía adicional legítima
        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $socioService->asignarMembresia($socio, 'ALB', 'MEN', $this->adminUser->name);

        $auditExtra = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ADQUISICION_MEMBRESIA_EXTRA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditExtra);
        $this->assertEquals('MANUAL', $auditExtra->origen);
        $this->assertEquals('SocioMembresia', $auditExtra->entidad_tipo);
        $this->assertEquals([['clave_membresia' => 'IND', 'estado' => 'MEN']], $auditExtra->datos_anteriores['membresias']);
        $this->assertEquals('ALB', $auditExtra->datos_nuevos['clave_membresia']);

        $socioService->bajaMembresia($socio, 'ALB', 'Baja membresia extra', $this->adminUser->name);

        $auditBaja = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_MEMBRESIA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditBaja);
        $this->assertEquals('MANUAL', $auditBaja->origen);
        $this->assertEquals('ALB', $auditBaja->datos_anteriores['clave_membresia']);
    }

    public function test_audit_socio_cambiar_estado_firma_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio(['firma' => 0]);

        $socioService->cambiarEstadoFirma($socio, true, $this->adminUser->name);

        $auditActiva = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ACTIVACION_FIRMA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditActiva);
        $this->assertEquals(0, $auditActiva->datos_anteriores['firma']);
        $this->assertEquals(1, $auditActiva->datos_nuevos['firma']);

        $socioService->cambiarEstadoFirma($socio, false, $this->adminUser->name);

        $auditInactiva = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditInactiva);
        $this->assertEquals(1, $auditInactiva->datos_anteriores['firma']);
        $this->assertEquals(0, $auditInactiva->datos_nuevos['firma']);
    }

    public function test_audit_integrante_lifecycle_payload_integrity(): void
    {
        $integranteService = app(IntegranteService::class);
        $socio = $this->createTestSocio();

        $integrante = $integranteService->registrar($socio, [
            'nombre_integrante' => 'Hijo',
            'apellido_p_integrante' => 'Challenger',
            'parentesco' => 'Hijo(a)',
        ], $this->adminUser->name);

        $auditReg = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditReg);
        $this->assertEquals('IntegrantesSocio', $auditReg->entidad_tipo);
        $this->assertEquals($integrante->id, $auditReg->entidad_id);
        $this->assertStringContainsString('Hijo Challenger', $auditReg->datos_nuevos['nombre_completo']);

        $integranteService->darDeBaja($integrante, 'Mayor de edad', $this->adminUser->name);

        $auditBaja = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditBaja);
        $this->assertNotNull($auditBaja->datos_nuevos['deleted_at']);

        $integranteService->reactivar($integrante, $this->adminUser->name);

        $auditReac = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_REACTIVACION_INTEGRANTE)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditReac);
        $this->assertNull($auditReac->datos_nuevos['deleted_at']);
    }

    public function test_audit_cuota_lifecycle_payload_integrity(): void
    {
        $cuotaService = app(CuotaService::class);
        $socio = $this->createTestSocio();
        $cuota = Cuota::create(['descripcion' => 'Cuota Fija Test', 'tipo' => 'FIJ', 'monto' => 350.00]);

        $socioCuota = $cuotaService->asignarCuotaFija($socio, $cuota, 400.00, null, $this->adminUser->name);

        $auditAsignar = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_ASIGNACION_CUOTA_FIJA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditAsignar);
        $this->assertEquals(400.00, $auditAsignar->datos_nuevos['monto_personalizado']);

        $cuotaService->actualizarMontoPersonalizado($socioCuota, 450.00, 'Concepto Especial', 'derecha', $this->adminUser->name);

        $auditCambio = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditCambio);
        $this->assertEquals(400.00, $auditCambio->datos_anteriores['monto_personalizado']);
        $this->assertEquals(450.00, $auditCambio->datos_nuevos['monto_personalizado']);

        $cuotaService->darDeBajaCuotaFija($socioCuota, 'Fin de cuota fija', $this->adminUser->name);

        $auditBaja = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_CUOTA_FIJA)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditBaja);
        $this->assertNotNull($auditBaja->datos_nuevos['deleted_at']);

        // Catálogo general (id_socio = null)
        $cuotaService->actualizarMontoCuota($cuota, 500.00, $this->adminUser->name);

        $auditCat = MovimientoAuditoria::where('tipo_movimiento', MovimientoAuditoria::TIPO_ACTUALIZACION_MONTO_CUOTA)
            ->where('entidad_id', $cuota->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditCat);
        $this->assertNull($auditCat->id_socio);
        $this->assertEquals(350.00, $auditCat->datos_anteriores['monto']);
        $this->assertEquals(500.00, $auditCat->datos_nuevos['monto']);
    }

    public function test_audit_recibo_y_cargo_lifecycle_payload_integrity(): void
    {
        $reciboService = app(ReciboService::class);
        $socio = $this->createTestSocio();

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Mantenimiento Test',
            'cargo' => 1200.00,
            'abono' => 1200.00,
            'saldo' => 0.00,
            'saldo_favor' => 0.00,
        ]);

        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Test Challenger',
            'total' => 1200.00,
            'fecha_pago' => now()->toDateString(),
            'hora_pago' => now()->toTimeString(),
            'corte_caja' => 0,
            'observaciones' => 'Cobro en ventanilla',
        ]);

        DB::table('detalles_recibo')->insert([
            'folio_recibo' => $recibo->folio,
            'id_estado_cuenta' => $cargo->id,
            'id_tipo_pago' => 1,
            'saldo_anterior' => 1200.00,
            'monto_pago' => 1200.00,
            'saldo' => 0.00,
            'saldo_favor_generado' => 0.00,
        ]);

        $reciboService->cancelarRecibo($recibo, 'Error en captura de recibo', $this->adminUser->name);

        $auditCancel = MovimientoAuditoria::where('tipo_movimiento', MovimientoAuditoria::TIPO_CANCELACION_RECIBO)
            ->where('entidad_id', (string)$recibo->folio)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditCancel);
        $this->assertEquals('Recibo', $auditCancel->entidad_tipo);
        $this->assertEquals($socio->id, $auditCancel->id_socio);
        $this->assertEquals('EMITIDO', $auditCancel->datos_anteriores['estado']);
        $this->assertEquals('CANCELADO', $auditCancel->datos_nuevos['estado']);

        $cargo->refresh();
        $this->assertEquals(0.00, (float) $cargo->abono);
        $this->assertEquals(1200.00, (float) $cargo->saldo);

        $reciboService->eliminarCargoEstadoCuenta($cargo, 'Cargo indebido', $this->adminUser->name);

        $auditElim = MovimientoAuditoria::where('tipo_movimiento', MovimientoAuditoria::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA)
            ->where('entidad_id', $cargo->id)
            ->latest('id')
            ->first();

        $this->assertNotNull($auditElim);
        $this->assertEquals('EstadoCuenta', $auditElim->entidad_tipo);
        $this->assertEquals($socio->id, $auditElim->id_socio);
        $this->assertNull($auditElim->datos_nuevos);
        $this->assertEquals(1200.00, $auditElim->datos_anteriores['cargo']);
    }

    public function test_audit_socio_baja_definitiva_payload_integrity(): void
    {
        $socioService = app(SocioService::class);
        $socio = $this->createTestSocio();

        $socioService->bajaDefinitiva($socio, 'Baja definitiva final', $this->adminUser->name);

        $audit = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO)
            ->latest('id')
            ->first();

        $this->assertNotNull($audit);
        $this->assertNull($audit->datos_anteriores['deleted_at']);
        $this->assertNotNull($audit->datos_nuevos['deleted_at']);
    }

    // =========================================================================
    // SECTION 2: TRANSACTION ATOMICITY & ROLLBACKS ON MID-OPERATION FAILURE
    // =========================================================================

    public function test_transaction_rollback_when_auditoria_fails_in_socio_baja_temporal(): void
    {
        $socio = $this->createTestSocio();
        $mb = SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        $mockAudit = Mockery::mock(AuditoriaService::class);
        $mockAudit->shouldReceive('registrarMovimiento')
            ->andThrow(new \RuntimeException("Fallo simulado de disco/auditoria en baja temporal"));

        $service = new SocioService($mockAudit);
        $auditoriaCountBefore = MovimientoAuditoria::count();

        try {
            $service->bajaTemporal($socio, 'Intento fallido', 'Challenger');
            $this->fail("Debería haber lanzado RuntimeException");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("Fallo simulado de disco/auditoria", $e->getMessage());
        }

        $this->assertDatabaseHas('socios_membresias', [
            'id' => $mb->id,
            'estado' => 'MEN',
        ]);
        $this->assertEquals($auditoriaCountBefore, MovimientoAuditoria::count());
    }

    public function test_transaction_rollback_when_auditoria_fails_in_integrante_registration(): void
    {
        $socio = $this->createTestSocio();

        $mockAudit = Mockery::mock(AuditoriaService::class);
        $mockAudit->shouldReceive('registrarMovimiento')
            ->andThrow(new \RuntimeException("Fallo simulado de auditoria"));

        $service = new IntegranteService($mockAudit);

        $integrantesBefore = IntegrantesSocio::count();
        $auditoriaCountBefore = MovimientoAuditoria::count();

        try {
            $service->registrar($socio, [
                'nombre_integrante' => 'Fantasma',
                'apellido_p_integrante' => 'Rollback',
            ], 'Challenger');
            $this->fail("Debería haber lanzado RuntimeException");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString("Fallo simulado de auditoria", $e->getMessage());
        }

        $this->assertEquals($integrantesBefore, IntegrantesSocio::count());
        $this->assertEquals($auditoriaCountBefore, MovimientoAuditoria::count());
        $this->assertDatabaseMissing('integrantes_socios', [
            'nombre_integrante' => 'Fantasma',
        ]);
    }

    public function test_transaction_rollback_when_receipt_cancellation_hits_applied_credit(): void
    {
        $socio = $this->createTestSocio();

        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Test Bloqueo',
            'total' => 800.00,
            'fecha_pago' => now()->toDateString(),
            'hora_pago' => now()->toTimeString(),
            'corte_caja' => 0,
            'observaciones' => 'Pago anticipado',
        ]);

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Mensualidad Bloqueada',
            'cargo' => 800.00,
            'abono' => 800.00,
            'saldo' => 0.00,
            'saldo_favor' => 0.00,
        ]);

        DB::table('detalles_recibo')->insert([
            'folio_recibo' => $recibo->folio,
            'id_estado_cuenta' => $cargo->id,
            'id_tipo_pago' => 1,
            'saldo_anterior' => 800.00,
            'monto_pago' => 800.00,
            'saldo' => 0.00,
            'saldo_favor_generado' => 100.00,
        ]);

        $saldoFavor = SaldoFavor::create([
            'folio_recibo_origen' => $recibo->folio,
            'saldo' => 100.00,
            'aplicado_a' => 9999999,
        ]);

        $reciboService = app(ReciboService::class);
        $auditsBefore = MovimientoAuditoria::count();

        try {
            $reciboService->cancelarRecibo($recibo, 'Cancelacion no permitida');
            $this->fail("Debería haber lanzado LogicException por saldo a favor ya aplicado");
        } catch (LogicException $e) {
            $this->assertStringContainsString("ya fue aplicado", $e->getMessage());
        }

        $recibo->refresh();
        $this->assertStringNotContainsString('[CANCELADO]', (string) $recibo->observaciones);

        $cargo->refresh();
        $this->assertEquals(800.00, (float) $cargo->abono);
        $this->assertEquals(0.00, (float) $cargo->saldo);
        $this->assertDatabaseHas('saldo_favor', ['id' => $saldoFavor->id]);
        $this->assertEquals($auditsBefore, MovimientoAuditoria::count());
    }

    public function test_transaction_rollback_when_deleting_charge_with_active_payments(): void
    {
        $socio = $this->createTestSocio();
        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cargo Con Pagos Activos',
            'cargo' => 500.00,
            'abono' => 200.00,
            'saldo' => 300.00,
            'saldo_favor' => 0.00,
        ]);

        $reciboService = app(ReciboService::class);
        $auditsBefore = MovimientoAuditoria::count();

        try {
            $reciboService->eliminarCargoEstadoCuenta($cargo, 'Eliminar ilegal');
            $this->fail("Debería haber lanzado LogicException porque registra abonos");
        } catch (LogicException $e) {
            $this->assertStringContainsString("registra abonos aplicados", $e->getMessage());
        }

        $this->assertDatabaseHas('estados_cuenta', ['id' => $cargo->id]);
        $this->assertEquals($auditsBefore, MovimientoAuditoria::count());
    }

    public function test_transaction_rollback_on_double_baja_definitiva(): void
    {
        $socio = $this->createTestSocio();
        $socioService = app(SocioService::class);

        $socioService->bajaDefinitiva($socio, 'Primera baja');
        $this->assertSoftDeleted('socios', ['id' => $socio->id]);
        $auditsAfterFirst = MovimientoAuditoria::count();

        try {
            $socioService->bajaDefinitiva($socio, 'Segunda baja indebida');
            $this->fail("Debería haber lanzado LogicException");
        } catch (LogicException $e) {
            $this->assertStringContainsString("ya se encuentra dado de baja definitiva", $e->getMessage());
        }

        $this->assertEquals($auditsAfterFirst, MovimientoAuditoria::count());
    }

    public function test_negative_quote_amount_rejected_without_persistence(): void
    {
        $socio = $this->createTestSocio();
        $cuota = Cuota::create([
            'descripcion' => 'Cuota Fija Arbitraria',
            'tipo' => 'FIJ',
            'monto' => 100.00,
        ]);

        $cuotaService = app(CuotaService::class);
        $cuotasCountBefore = SocioCuota::count();
        $auditsBefore = MovimientoAuditoria::count();

        try {
            $cuotaService->asignarCuotaFija($socio, $cuota, -50.00);
            $this->fail("Debería haber lanzado InvalidArgumentException");
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("no puede ser negativo", $e->getMessage());
        }

        $this->assertEquals($cuotasCountBefore, SocioCuota::count());
        $this->assertEquals($auditsBefore, MovimientoAuditoria::count());
    }

    public function test_invalid_text_position_rejected_without_persistence(): void
    {
        $socio = $this->createTestSocio();
        $cuota = Cuota::create([
            'descripcion' => 'Cuota Arbitraria',
            'tipo' => 'FIJ',
            'monto' => 100.00,
        ]);

        $cuotaService = app(CuotaService::class);
        $socioCuota = $cuotaService->asignarCuotaFija($socio, $cuota, 150.00);

        $auditsBefore = MovimientoAuditoria::count();

        try {
            $cuotaService->actualizarMontoPersonalizado($socioCuota, 200.00, 'Texto', 'centro');
            $this->fail("Debería haber lanzado InvalidArgumentException");
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("debe ser 'izquierda' o 'derecha'", $e->getMessage());
        }

        $socioCuota->refresh();
        $this->assertEquals(150.00, (float) $socioCuota->monto_personalizado);
        $this->assertNull($socioCuota->texto_concepto);
        $this->assertEquals($auditsBefore, MovimientoAuditoria::count());
    }

    // =========================================================================
    // SECTION 3: FULL WORKFLOW WITH LOCKER CASCADE & LIVEWIRE TOUCHPOINTS
    // =========================================================================

    public function test_full_locker_cascade_and_audit_consistency_on_socio_baja(): void
    {
        $socio = $this->createTestSocio();
        $socioService = app(SocioService::class);
        $cuotaService = app(CuotaService::class);

        $cuotaLocker = Cuota::create(['descripcion' => 'Renta Casillero', 'tipo' => 'FIJ', 'monto' => 200.00]);
        $locker = Locker::create([
            'numero' => 9999,
            'seccion' => LockersConstants::ENUM_SECCION_LOCKER['CABALLEROS'],
            'estado_actual' => 'OCUPADO',
            'id_socio_actual' => $socio->id,
            'fecha_asignacion' => now()->toDateString(),
        ]);

        \App\Models\HistorialAsignacionLocker::create([
            'id_locker' => $locker->id_locker,
            'id_socio' => $socio->id,
            'nombre' => 'Test Titular',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => null,
        ]);

        $socioCuota = $cuotaService->asignarCuotaFija($socio, $cuotaLocker, null, $locker->id_locker);

        $socioService->bajaTemporal($socio, 'Baja y liberacion casillero');

        $locker->refresh();
        $this->assertEquals('DISPONIBLE', $locker->estado_actual);
        $this->assertNull($locker->id_socio_actual);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio' => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
        ]);
    }

    // =========================================================================
    // SECTION 4: LIVEWIRE TOUCHPOINTS DELEGATION & AUDIT VERIFICATION
    // =========================================================================

    public function test_livewire_lista_socios_delete_and_restore_delegates_to_service_with_audit(): void
    {
        $socio = $this->createTestSocio();

        $component = new \App\Livewire\Sistemas\Recepcion\ListaSocios();

        $component->deleteSocio($socio->id);

        $this->assertSoftDeleted('socios', ['id' => $socio->id]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio' => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            'origen' => 'MANUAL',
        ]);

        $component->restoreSocio($socio->id);

        $socio->refresh();
        $this->assertNull($socio->deleted_at);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio' => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'origen' => 'MANUAL',
        ]);
    }

    public function test_livewire_editar_cuotas_guardar_delegates_to_cuota_service_with_audit(): void
    {
        $socio = $this->createTestSocio();
        $cuota = Cuota::create(['descripcion' => 'Renta Sala', 'tipo' => 'FIJ', 'monto' => 500.00]);
        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'monto_personalizado' => 500.00,
        ]);

        $component = new \App\Livewire\Sistemas\Recepcion\EditarCuotas();
        $component->id_socio = $socio->id;
        $component->cuotas = [
            [
                'id' => $socioCuota->id,
                'monto_personalizado' => '750.00',
                'texto_concepto' => 'Descuento VIP',
                'posicion_texto' => 'derecha',
            ]
        ];

        $component->guardar();

        $socioCuota->refresh();
        $this->assertEquals(750.00, (float) $socioCuota->monto_personalizado);
        $this->assertEquals('Descuento VIP', $socioCuota->texto_concepto);
        $this->assertEquals('derecha', $socioCuota->posicion_texto);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio' => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            'origen' => 'MANUAL',
        ]);
    }

    public function test_livewire_cuotas_confirmar_edit_delegates_to_cuota_service_with_audit(): void
    {
        $cuota = Cuota::create(['descripcion' => 'Cuota Catalogo General', 'tipo' => 'FIJ', 'monto' => 1000.00]);

        $component = new \App\Livewire\Sistemas\Recepcion\Cuotas();
        $component->editar_id = $cuota->id;
        $component->editar_descripcion = 'Cuota Catalogo Modificada';
        $component->editar_tipo = 'FIJ';
        $component->editar_monto = 1250.00;

        $component->confirmarEdit();

        $cuota->refresh();
        $this->assertEquals(1250.00, (float) $cuota->monto);
        $this->assertEquals('Cuota Catalogo Modificada', $cuota->descripcion);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ACTUALIZACION_MONTO_CUOTA,
            'entidad_id' => $cuota->id,
            'id_socio' => null,
            'origen' => 'MANUAL',
        ]);
    }

    public function test_livewire_socio_form_eliminar_integrante_delegates_to_integrante_service_with_audit(): void
    {
        $socio = $this->createTestSocio();
        $integrante = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Familiar',
            'apellido_p_integrante' => 'Formulario',
            'parentesco' => 'Hijo',
        ]);

        $component = new \App\Livewire\Sistemas\Recepcion\ListaSocios();
        $form = new \App\Livewire\Forms\SocioForm($component, 'form');
        $form->eliminar_integrante(['id' => $integrante->id]);

        $this->assertSoftDeleted('integrantes_socios', ['id' => $integrante->id]);
        $this->assertDatabaseHas('movimientos_auditoria', [
            'id_socio' => $socio->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
            'origen' => 'MANUAL',
        ]);
    }
}
