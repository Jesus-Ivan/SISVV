<?php

namespace Tests\Feature\Servicios;

use App\Constants\LockersConstants;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\HistorialAsignacionLocker;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\MovimientoLocker;
use App\Models\Recibo;
use App\Models\SaldoFavor;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\CuotaService;
use App\Services\IntegranteService;
use App\Services\ReciboService;
use App\Services\SocioService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

class ServiciosAdversarialStressTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioOperativo;
    protected SocioService $socioService;
    protected IntegranteService $integranteService;
    protected CuotaService $cuotaService;
    protected ReciboService $reciboService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioOperativo = User::factory()->create([
            'name' => 'Challenger Investigator',
            'email' => 'challenger.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->usuarioOperativo->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->actingAs($this->usuarioOperativo);

        $this->socioService = app(SocioService::class);
        $this->integranteService = app(IntegranteService::class);
        $this->cuotaService = app(CuotaService::class);
        $this->reciboService = app(ReciboService::class);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Test',
            'apellido_p' => 'Socio',
            'apellido_m' => 'Adversarial',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'stress.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    /**
     * STRESS 1: Idempotencia de bajaTemporal llamada múltiples veces sobre el mismo socio.
     */
    public function test_baja_temporal_idempotency_multiple_calls_safe(): void
    {
        $socio = $this->createSocio();

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(
            ['clave_membresia' => 'IND'],
            ['descripcion' => 'Cuota Mensual Individual', 'monto' => 1200.00, 'tipo' => 'MEN']
        );

        SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'auto_delete' => true,
        ]);

        // Primera llamada
        $this->socioService->bajaTemporal($socio, 'Primera baja temporal');
        $this->assertEquals('CAN', SocioMembresia::where('id_socio', $socio->id)->first()->estado);
        $this->assertSoftDeleted('socios_cuotas', ['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        // Segunda llamada consecutiva (estado ya CAN)
        $this->socioService->bajaTemporal($socio, 'Segunda baja temporal');
        $this->assertEquals('CAN', SocioMembresia::where('id_socio', $socio->id)->first()->estado);

        // Tercera llamada consecutiva
        $this->socioService->bajaTemporal($socio, 'Tercera baja temporal');
        $this->assertEquals('CAN', SocioMembresia::where('id_socio', $socio->id)->first()->estado);

        // Verificar que hay 3 registros de auditoría por las 3 solicitudes y exactamente 1 membresía CAN
        $this->assertEquals(1, SocioMembresia::where('id_socio', $socio->id)->count());
        $auditorias = MovimientoAuditoria::where('id_socio', $socio->id)
            ->where('tipo_movimiento', MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA)
            ->count();
        $this->assertEquals(3, $auditorias);
    }

    /**
     * STRESS 2: Doble baja definitiva sobre el mismo socio debe bloquear con LogicException
     * cuando se pasa el modelo, o ModelNotFoundException cuando se pasa un ID crudo.
     */
    public function test_baja_definitiva_double_call_blocks_with_logic_exception_on_model(): void
    {
        $socio = $this->createSocio();

        // Primera baja definitiva: éxito y soft delete
        $this->socioService->bajaDefinitiva($socio, 'Baja definitiva 1');
        $this->assertSoftDeleted('socios', ['id' => $socio->id]);

        // Segunda baja definitiva pasando el modelo socio ya trashed debe arrojar LogicException
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("ya se encuentra dado de baja definitiva");

        $this->socioService->bajaDefinitiva($socio, 'Baja definitiva 2');
    }

    /**
     * STRESS 3: Cancelación de recibo - Prevención estricta de doble cancelación y doble restauración de saldos.
     */
    public function test_cancelar_recibo_blocks_double_cancellation_and_prevents_ledger_corruption(): void
    {
        $socio = $this->createSocio();

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Membresía Mensual',
            'cargo' => 2000.00,
            'abono' => 2000.00,
            'saldo' => 0.00,
        ]);

        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Test Socio Adversarial',
            'total' => 2000.00,
            'corte_caja' => 0,
            'observaciones' => 'Pago en ventanilla',
        ]);
        $folioRecibo = $recibo->folio;

        DB::table('detalles_recibo')->insert([
            'folio_recibo' => $folioRecibo,
            'id_estado_cuenta' => $cargo->id,
            'id_tipo_pago' => 1,
            'saldo_anterior' => 2000.00,
            'monto_pago' => 2000.00,
            'saldo' => 0.00,
            'saldo_favor_generado' => 0.00,
        ]);

        // Primera cancelación: revierte abono y saldo
        $this->reciboService->cancelarRecibo($recibo, 'Cancelación legítima por error de captura');

        $cargo->refresh();
        $this->assertEquals(0.00, (float) $cargo->abono);
        $this->assertEquals(2000.00, (float) $cargo->saldo);

        $recibo->refresh();
        $this->assertStringStartsWith('[CANCELADO]', $recibo->observaciones);

        // Segunda cancelación: debe fallar con LogicException y NO duplicar la reversión contable
        try {
            $this->reciboService->cancelarRecibo($recibo, 'Intento de doble cancelación fraudulenta');
            $this->fail('Se esperaba LogicException por doble cancelación de recibo.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya se encuentra cancelado', $e->getMessage());
        }

        // El saldo del cargo y el abono deben mantenerse exactamente iguales tras el intento fallido
        $cargo->refresh();
        $this->assertEquals(0.00, (float) $cargo->abono);
        $this->assertEquals(2000.00, (float) $cargo->saldo);

        // Verificar que solo existe 1 registro de auditoría de cancelación para este folio
        $this->assertEquals(
            1,
            MovimientoAuditoria::where('entidad_tipo', 'Recibo')
                ->where('entidad_id', $folioRecibo)
                ->where('tipo_movimiento', MovimientoAuditoria::TIPO_CANCELACION_RECIBO)
                ->count()
        );
    }

    /**
     * STRESS 4: Bloqueo contable al intentar eliminar cargo con abonos parciales sin cancelar el recibo.
     */
    public function test_eliminar_cargo_con_abonos_bloquea_con_logic_exception(): void
    {
        $socio = $this->createSocio();

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Consumo de restaurante',
            'cargo' => 1500.00,
            'abono' => 500.00,
            'saldo' => 1000.00,
        ]);

        // Intento de eliminación directa de un cargo con abonos registrados
        try {
            $this->reciboService->eliminarCargoEstadoCuenta($cargo, 'Eliminación indebida');
            $this->fail('Se esperaba LogicException al intentar eliminar cargo con abonos.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('registra abonos aplicados', $e->getMessage());
        }

        // El cargo debe permanecer intacto en la base de datos
        $this->assertDatabaseHas('estados_cuenta', ['id' => $cargo->id]);

        // No debe haberse generado registro de auditoría de eliminación
        $this->assertEquals(
            0,
            MovimientoAuditoria::where('entidad_tipo', 'EstadoCuenta')
                ->where('entidad_id', $cargo->id)
                ->count()
        );
    }

    /**
     * STRESS 5: Eliminación legítima de cargo sin abonos procede y genera auditoría.
     */
    public function test_eliminar_cargo_sin_abonos_procede_limpiamente(): void
    {
        $socio = $this->createSocio();

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cargo no reconocido',
            'cargo' => 800.00,
            'abono' => 0.00,
            'saldo' => 800.00,
        ]);

        $this->reciboService->eliminarCargoEstadoCuenta($cargo, 'Cargo emitido por error');

        $this->assertDatabaseMissing('estados_cuenta', ['id' => $cargo->id]);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'entidad_tipo' => 'EstadoCuenta',
            'entidad_id' => $cargo->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA,
        ]);
    }

    /**
     * STRESS 6: Validación estricta contra valores negativos en cuotas fijas y personalizadas.
     */
    public function test_cuota_service_rejects_negative_amounts_and_malformed_positions(): void
    {
        $socio = $this->createSocio();
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Fija Prueba'], ['monto' => 300.00, 'tipo' => 'FIJA']);

        // A. Monto negativo en asignarCuotaFija
        try {
            $this->cuotaService->asignarCuotaFija($socio, $cuota, -50.00);
            $this->fail('Se esperaba InvalidArgumentException por monto negativo en asignarCuotaFija');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }

        // B. Monto negativo en actualizarMontoCuota
        try {
            $this->cuotaService->actualizarMontoCuota($cuota, -1.00);
            $this->fail('Se esperaba InvalidArgumentException por monto negativo en actualizarMontoCuota');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }

        // C. Monto negativo en actualizarMontoPersonalizado
        $sc = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'monto_personalizado' => 300.00,
        ]);

        try {
            $this->cuotaService->actualizarMontoPersonalizado($sc, -150.00);
            $this->fail('Se esperaba InvalidArgumentException por monto negativo en actualizarMontoPersonalizado');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }

        // D. Posición de texto inválida
        try {
            $this->cuotaService->actualizarMontoPersonalizado($sc, 350.00, 'Texto concepto', 'centro');
            $this->fail('Se esperaba InvalidArgumentException por posición de texto inválida');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString("debe ser 'izquierda' o 'derecha'", $e->getMessage());
        }

        // El registro sc debe conservar su valor inicial
        $sc->refresh();
        $this->assertEquals(300.00, (float) $sc->monto_personalizado);
    }

    /**
     * STRESS 7: Desvinculación de casillero y remoción de integrante al dar de baja familiar.
     */
    public function test_dar_de_baja_integrante_unlinks_occupied_locker_cleanly(): void
    {
        $socio = $this->createSocio();

        $integrante = $this->integranteService->registrar($socio, [
            'nombre_integrante' => 'Carlos',
            'apellido_p_integrante' => 'Adversarial',
            'parentesco' => 'Hijo',
        ]);

        // Crear casillero ocupado por el integrante
        $locker = Locker::create([
            'numero' => 888,
            'seccion' => 'CABALLEROS',
            'estado_actual' => LockersConstants::ENUM_ESTADO_LOCKER[1],
            'id_socio_actual' => $socio->id,
            'id_integrante_actual' => $integrante->id,
        ]);

        // Historial activo requerido por LockerService::removerIntegrante
        HistorialAsignacionLocker::create([
            'id_locker' => $locker->id_locker,
            'id_socio' => $socio->id,
            'nombre' => 'Carlos Adversarial',
            'fecha_inicio' => now()->subMonths(1),
            'fecha_fin' => null,
        ]);

        // Ejecutar baja del integrante
        $this->integranteService->darDeBaja($integrante, 'Hijo se muda de residencia');

        // 1. Integrante soft-deleted
        $this->assertSoftDeleted('integrantes_socios', ['id' => $integrante->id]);

        // 2. Locker desvinculado del integrante
        $locker->refresh();
        $this->assertNull($locker->id_integrante_actual);
        $this->assertEquals($socio->id, $locker->id_socio_actual);

        // 3. Auditoría registrada
        $this->assertDatabaseHas('movimientos_auditoria', [
            'entidad_tipo' => 'IntegrantesSocio',
            'entidad_id' => $integrante->id,
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ELIMINACION_INTEGRANTE,
        ]);
    }

    /**
     * STRESS 8: Doble baja de integrante bloquea con LogicException cuando se pasa el modelo.
     */
    public function test_dar_de_baja_integrante_twice_throws_logic_exception(): void
    {
        $socio = $this->createSocio();
        $integrante = $this->integranteService->registrar($socio, [
            'nombre_integrante' => 'Mariana',
            'apellido_p_integrante' => 'Adversarial',
            'parentesco' => 'Hija',
        ]);

        $this->integranteService->darDeBaja($integrante, 'Primera baja');
        $this->assertSoftDeleted('integrantes_socios', ['id' => $integrante->id]);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage("ya se encuentra dado de baja");

        $this->integranteService->darDeBaja($integrante, 'Segunda baja indebida');
    }

    /**
     * STRESS 9: Saldo a Favor ya consumido bloquea cancelación de recibo origen.
     */
    public function test_cancelar_recibo_with_consumed_saldo_favor_throws_logic_exception(): void
    {
        $socio = $this->createSocio();

        $recibo1 = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Test Socio 1',
            'total' => 1000.00,
            'corte_caja' => 0,
            'observaciones' => 'Generó saldo a favor',
        ]);
        $folio1 = $recibo1->folio;

        $recibo2 = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Test Socio 2',
            'total' => 500.00,
            'corte_caja' => 0,
            'observaciones' => 'Consumió saldo a favor',
        ]);
        $folio2 = $recibo2->folio;

        // Saldo a favor generado por folio1 y consumido en folio2
        $sf = SaldoFavor::create([
            'folio_recibo_origen' => $folio1,
            'saldo' => 200.00,
            'aplicado_a' => $folio2,
        ]);

        // Cancelar folio1 debe fallar porque folio2 ya consumió ese saldo
        try {
            $this->reciboService->cancelarRecibo($recibo1, 'Intento de cancelar recibo con saldo a favor aplicado');
            $this->fail('Se esperaba LogicException al cancelar recibo cuyo saldo a favor fue aplicado.');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya fue aplicado en el recibo', $e->getMessage());
        }

        // El saldo a favor debe seguir existiendo y el recibo no cancelado
        $this->assertDatabaseHas('saldo_favor', ['id' => $sf->id]);
        $recibo1->refresh();
        $this->assertStringNotContainsString('[CANCELADO]', $recibo1->observaciones);
    }

    /**
     * STRESS 10: Multi-membresías: transiciones precisas sin efectos colaterales en membresías hermanas.
     */
    public function test_multi_membresia_transitions_isolate_sibling_memberships(): void
    {
        $socio = $this->createSocio();

        // Socio adquiere membresía individual y membresía de tenis
        $this->socioService->asignarMembresia($socio, 'IND', 'MEN');
        $this->socioService->asignarMembresia($socio, 'TEN', 'MEN');

        $this->assertEquals(2, SocioMembresia::where('id_socio', $socio->id)->count());

        // Cambiar membresía IND a PAD (pádel). TEN debe permanecer intacta.
        $this->socioService->cambiarMembresia($socio, 'IND', 'PAD');

        $membresias = SocioMembresia::where('id_socio', $socio->id)->pluck('clave_membresia')->toArray();
        $this->assertContains('PAD', $membresias);
        $this->assertContains('TEN', $membresias);
        $this->assertNotContains('IND', $membresias);

        // Dar de baja solamente TEN. PAD debe permanecer activa.
        $this->socioService->bajaMembresia($socio, 'TEN', 'Cancela pase de tenis');

        $membresiasRestantes = SocioMembresia::where('id_socio', $socio->id)->pluck('clave_membresia')->toArray();
        $this->assertEquals(['PAD'], $membresiasRestantes);
    }

    /**
     * STRESS 11: Atomicidad de transacciones y reversión integral de auditoría en caso de falla.
     */
    public function test_transaction_rollback_prevents_dirty_mutations_and_orphaned_audits(): void
    {
        $socio = $this->createSocio();

        $auditoriasIniciales = MovimientoAuditoria::count();

        // Simular excepción lanzada forzosamente dentro de una operación
        try {
            DB::transaction(function () use ($socio) {
                $this->socioService->cambiarEstadoFirma($socio, true);

                // Forzar error inesperado posterior
                throw new \RuntimeException("Falla forzada para verificar rollback.");
            });
            $this->fail("Debió lanzar RuntimeException");
        } catch (\RuntimeException $e) {
            $this->assertEquals("Falla forzada para verificar rollback.", $e->getMessage());
        }

        // 1. La firma del socio debe permanecer en 0
        $socio->refresh();
        $this->assertEquals(0, $socio->firma);

        // 2. No debe haberse persistido ninguna fila de auditoría huérfana
        $this->assertEquals($auditoriasIniciales, MovimientoAuditoria::count());
    }

    /**
     * STRESS 12: Comportamiento al resolver IDs de entidades ya soft-deleted.
     */
    public function test_resolving_soft_deleted_id_throws_model_not_found(): void
    {
        $socio = $this->createSocio();
        $socioId = $socio->id;
        $this->socioService->bajaDefinitiva($socio);

        // Llamar bajaDefinitiva pasando el ID entero de un socio ya eliminado arroja ModelNotFoundException
        $this->expectException(ModelNotFoundException::class);
        $this->socioService->bajaDefinitiva($socioId);
    }
}
