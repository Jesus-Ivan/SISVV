<?php

namespace Tests\Feature\Adversarial;

use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\MovimientoAuditoria;
use App\Models\Recibo;
use App\Models\SaldoFavor;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TareaProgramada;
use App\Models\User;
use App\Models\UserPermisos;
use App\Services\AuditoriaService;
use App\Services\CuotaService;
use App\Services\IntegranteService;
use App\Services\ReciboService;
use App\Services\SocioService;
use App\Services\TareaProgramadaService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;
use Throwable;

class ChallengerM5DomainStressTest extends TestCase
{
    use DatabaseTransactions;

    protected User $user;
    protected AuditoriaService $auditoriaService;
    protected SocioService $socioService;
    protected IntegranteService $integranteService;
    protected CuotaService $cuotaService;
    protected ReciboService $reciboService;
    protected TareaProgramadaService $tareaService;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create(['name' => 'Challenger M5 Tester']);
        UserPermisos::create(['id_user' => $this->user->id, 'clave_departamento' => 'SIS']);
        $this->actingAs($this->user);

        $this->auditoriaService   = app(AuditoriaService::class);
        $this->socioService       = app(SocioService::class);
        $this->integranteService  = app(IntegranteService::class);
        $this->cuotaService       = app(CuotaService::class);
        $this->reciboService      = app(ReciboService::class);
        $this->tareaService       = app(TareaProgramadaService::class);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre'         => 'Test',
            'apellido_p'     => 'Challenger',
            'apellido_m'     => 'M5',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'challenger.' . uniqid() . '@test.com',
            'firma'          => 0,
        ], $overrides));
    }

    // =========================================================================
    // 1. CONCURRENCY, RACE CONDITIONS & STATE MACHINE (Finding M3-C1)
    // =========================================================================

    /**
     * EMPIRICAL FINDING M3-C1 HARDENED:
     * TareaProgramadaService::ejecutarTarea() enforces an atomic Compare-And-Swap (CAS) guard.
     * When a task is already EN_PROCESO, ejecutarTarea() rejects/skips concurrent re-execution
     * atomically (affected === 0), preventing duplicate execution and attempt inflation.
     */
    public function test_concurrent_double_execution_on_en_proceso_task(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->user->id);

        $this->assertEquals(TareaProgramada::ESTADO_PENDIENTE, $tarea->estado);

        // Worker 1 marks the task EN_PROCESO
        $tarea->marcarEnProceso();
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tarea->fresh()->estado);
        $this->assertEquals(1, $tarea->fresh()->intentos);

        // Worker 2 attempts to execute the same task while it is already EN_PROCESO
        // In the hardened system with CAS guard, Worker 2 is skipped atomically.
        $this->tareaService->ejecutarTarea($tarea);

        $tareaF = $tarea->fresh();
        $this->assertEquals(1, $tareaF->intentos, 'Worker 2 skipped task in EN_PROCESO state via CAS guard without incrementing intentos');
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tareaF->estado);
        $this->assertEquals(0, $socio->fresh()->firma, 'Domain action was not executed twice');
    }

    /**
     * EMPIRICAL FINDING HARDENED: In-flight cancellation protection.
     * Canceling a task while it is EN_PROCESO is strictly forbidden with LogicException.
     */
    public function test_canceling_en_proceso_task_overwritten_by_worker_completion(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->user->id);

        // Worker marks task EN_PROCESO
        $tarea->marcarEnProceso();
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tarea->fresh()->estado);

        // Admin cancels the task during processing: must throw LogicException
        try {
            $this->tareaService->cancelarTarea($tarea, 'Admin canceled during execution');
            $this->fail('cancelarTarea on EN_PROCESO task must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('se encuentra actualmente en ejecución (EN_PROCESO)', $e->getMessage());
        }

        // State remains EN_PROCESO
        $this->assertEquals(TareaProgramada::ESTADO_EN_PROCESO, $tarea->fresh()->estado);

        // Worker completes and marks executed
        $tarea->marcarEjecutada(['result' => 'finished']);

        // State is successfully updated to EJECUTADA by the worker
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado, 'Worker successfully marked completed task as EJECUTADA');
    }

    /**
     * Idempotency verification: calling ejecutarTarea on EJECUTADA task is a strict noop.
     */
    public function test_ejecutar_tarea_on_already_ejecutada_task_is_strict_noop(): void
    {
        $socio = $this->createSocio(['firma' => 0]);

        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now(),
            'payload'           => ['id_socio' => $socio->id, 'habilitar' => true],
        ], $this->user->id);

        $this->tareaService->ejecutarTarea($tarea);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $tarea->fresh()->estado);
        $this->assertEquals(1, $tarea->fresh()->intentos);

        $auditCountBefore = MovimientoAuditoria::count();

        // Second call
        $this->tareaService->ejecutarTarea($tarea);

        // Must remain 1 intento and no new audit record
        $this->assertEquals(1, $tarea->fresh()->intentos);
        $this->assertEquals($auditCountBefore, MovimientoAuditoria::count());
    }

    // =========================================================================
    // 2. TRANSACTIONAL ROLLBACK & ATOMIC INTEGRITY
    // =========================================================================

    /**
     * Test 3-level deep nested transaction with domain service and audit logging.
     * An unhandled exception in the innermost block must completely roll back all
     * domain mutations and audit records.
     */
    public function test_deep_nested_transaction_rollback_reverts_domain_and_audit(): void
    {
        $socio = $this->createSocio();
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Nested Test'], ['monto' => 150.00, 'tipo' => 'FIJA']);

        $tokenDesc = 'NESTED_ROLLBACK_' . uniqid();

        try {
            DB::transaction(function () use ($socio, $cuota, $tokenDesc) {
                // Level 1: SocioService action
                $this->socioService->cambiarEstadoFirma($socio, true);

                DB::transaction(function () use ($socio, $cuota, $tokenDesc) {
                    // Level 2: CuotaService action
                    $this->cuotaService->asignarCuotaFija($socio, $cuota, 120.00);

                    DB::transaction(function () use ($tokenDesc) {
                        // Level 3: Auditoria directly
                        $this->auditoriaService->registrarMovimiento(
                            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
                            entidadTipo: 'Socio',
                            entidadId: 99999,
                            idSocio: null,
                            socioNombre: 'Test',
                            idUsuario: $this->user->id,
                            usuarioNombre: $this->user->name,
                            departamento: 'SIS',
                            origen: 'MANUAL',
                            descripcion: $tokenDesc
                        );

                        // Trigger catastrophic rollback
                        throw new \RuntimeException('Simulated catastrophic failure in nested level 3');
                    });
                });
            });
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Simulated catastrophic failure', $e->getMessage());
        }

        // Verify everything rolled back
        $socio->refresh();
        $this->assertEquals(0, $socio->firma, 'Firma activation must be rolled back');
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->count(), 'Cuota assignment must be rolled back');
        $this->assertDatabaseMissing('movimientos_auditoria', ['descripcion' => $tokenDesc]);
    }

    /**
     * Test error handling during scheduled task execution.
     * When task payload is invalid or domain logic fails:
     * - Task must be marked FALLIDA
     * - The exception message must be captured in 'resultado'
     * - The caller receives the re-thrown exception
     * - No orphaned partial audit record is left
     */
    public function test_scheduled_task_failure_captures_error_and_trace_cleanly(): void
    {
        $tarea = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_PRE_FACTURACION,
            // Missing id_socio to trigger exception
            'payload'           => ['motivo' => 'Invalid payload test without id_socio'],
        ], $this->user->id);

        $threw = false;
        try {
            $this->tareaService->ejecutarTarea($tarea);
        } catch (Throwable $e) {
            $threw = true;
            $this->assertInstanceOf(InvalidArgumentException::class, $e);
            $this->assertStringContainsString("Falta 'id_socio'", $e->getMessage());
        }

        $this->assertTrue($threw);

        $tarea->refresh();
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $tarea->estado);
        $this->assertArrayHasKey('error', $tarea->resultado);
        $this->assertStringContainsString("Falta 'id_socio'", $tarea->resultado['error']);
        $this->assertArrayHasKey('trace', $tarea->resultado);
        $this->assertArrayHasKey('fallido_en', $tarea->resultado);
    }

    // =========================================================================
    // 3. BOUNDARY, EXTREME PAYLOADS & SANITIZATION
    // =========================================================================

    /**
     * Multibyte Unicode, emojis (4-byte UTF-8), and foreign characters in AuditoriaService.
     * Must persist faithfully in JSON snapshots and text columns.
     */
    public function test_multibyte_utf8_emojis_and_scripts_in_auditoria(): void
    {
        $socio = $this->createSocio();

        $emojiPayload = [
            'nombre_socio' => 'José María 🚀 Ñandú',
            'caracteres'   => '日本語 / العربية / Русский / 👨‍👩‍👧‍👦',
            'simbolos'     => '© ® ™ € £ ¥ § ¶ † ‡ • ★ ⚡ ☕',
            'anidado'      => [
                'detalles' => 'Observación: "comillas", \'simples\', <etiquetas>, & ampersand',
            ],
        ];

        $descripcion = 'Auditoría con emojis 🚀🔥🎉 y caracteres multibyte Ñandú: ' . str_repeat('★', 50);

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $socio->id,
            idSocio: $socio->id,
            socioNombre: $socio->nombre,
            idUsuario: $this->user->id,
            usuarioNombre: $this->user->name,
            departamento: 'SIS',
            origen: 'MANUAL',
            datosAnteriores: null,
            datosNuevos: $emojiPayload,
            descripcion: $descripcion
        );

        $this->assertNotNull($mov->id);
        $reloaded = MovimientoAuditoria::find($mov->id);
        $this->assertEquals($emojiPayload, $reloaded->datos_nuevos);
        $this->assertEquals($descripcion, $reloaded->descripcion);
    }

    /**
     * Payload depth limit sanitization (depth > 5 triggers truncation alert).
     */
    public function test_auditoria_sanitizar_payload_depth_limiting(): void
    {
        $deepPayload = [
            'l1' => [
                'l2' => [
                    'l3' => [
                        'l4' => [
                            'l5' => [
                                'l6' => [
                                    'l7' => 'too_deep_value',
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];

        $sanitizado = $this->auditoriaService->sanitizarPayload($deepPayload);
        $this->assertIsArray($sanitizado);

        // Level 6 reached depth > 5 and must contain the depth limit alert
        $level6 = $sanitizado['l1']['l2']['l3']['l4']['l5']['l6'];
        $this->assertEquals(['_alerta' => '[LIMITE_PROFUNDIDAD_ALCANZADO]'], $level6);
    }

    /**
     * Sensitive credential redaction in AuditoriaService.
     */
    public function test_auditoria_redacts_passwords_and_tokens(): void
    {
        $sensitivePayload = [
            'username'     => 'admin',
            'password'     => 'SuperSecret123!',
            'contrasena'   => 'ClaveSecreta',
            'token'        => 'Bearer eyJhbGciOi...',
            'credit_card'  => '4111222233334444',
            'cvv'          => '123',
            'pin'          => '9876',
            'safe_field'   => 'Este campo no es sensible',
        ];

        $sanitizado = $this->auditoriaService->sanitizarPayload($sensitivePayload);

        $this->assertEquals('[REDACTED]', $sanitizado['password']);
        $this->assertEquals('[REDACTED]', $sanitizado['contrasena']);
        $this->assertEquals('[REDACTED]', $sanitizado['token']);
        $this->assertEquals('[REDACTED]', $sanitizado['credit_card']);
        $this->assertEquals('[REDACTED]', $sanitizado['cvv']);
        $this->assertEquals('[REDACTED]', $sanitizado['pin']);
        $this->assertEquals('Este campo no es sensible', $sanitizado['safe_field']);
    }

    /**
     * Negative amount rejection across CuotaService.
     */
    public function test_cuota_service_rejects_negative_amounts(): void
    {
        $socio = $this->createSocio();
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Negativa'], ['monto' => 100.00, 'tipo' => 'FIJA']);

        // 1. asignarCuotaFija with negative monto
        try {
            $this->cuotaService->asignarCuotaFija($socio, $cuota, -50.00);
            $this->fail('asignarCuotaFija should reject negative monto');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }

        // 2. actualizarMontoCuota with negative monto
        try {
            $this->cuotaService->actualizarMontoCuota($cuota, -10.00);
            $this->fail('actualizarMontoCuota should reject negative monto');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }

        // 3. actualizarMontoPersonalizado with negative monto
        $sc = SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);
        try {
            $this->cuotaService->actualizarMontoPersonalizado($sc, -0.01);
            $this->fail('actualizarMontoPersonalizado should reject negative monto');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no puede ser negativo', $e->getMessage());
        }
    }

    /**
     * Extreme and decimal precision values in CuotaService ($0.00, $99999.99).
     */
    public function test_cuota_service_supports_zero_and_precision_amounts(): void
    {
        $socio = $this->createSocio();
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Cero Test'], ['monto' => 0.00, 'tipo' => 'FIJA']);

        // Asignar monto 0.00 (cuota de cortesía o sin costo)
        $sc = $this->cuotaService->asignarCuotaFija($socio, $cuota, 0.00);
        $this->assertEquals(0.00, (float)$sc->fresh()->monto_personalizado);

        // Actualizar monto a 1234.56
        $this->cuotaService->actualizarMontoPersonalizado($sc, 1234.56, 'Prueba concepto', 'derecha');
        $this->assertEquals(1234.56, (float)$sc->fresh()->monto_personalizado);
        $this->assertEquals('Prueba concepto', $sc->fresh()->texto_concepto);
        $this->assertEquals('derecha', $sc->fresh()->posicion_texto);
    }

    // =========================================================================
    // 4. SOFT-DELETE & ENTITY LIFECYCLE INTERACTIONS
    // =========================================================================

    /**
     * EMPIRICAL FINDING:
     * When a soft-deleted Socio model instance is passed to bajaTemporal(),
     * resolverSocio() returns it without checking trashed(), allowing
     * bajaTemporal() to mutate memberships on a soft-deleted socio.
     * When passed as an integer ID, Socio::findOrFail() throws ModelNotFoundException.
     */
    public function test_soft_deleted_socio_interaction_in_baja_temporal(): void
    {
        $socio = $this->createSocio();
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);

        // Soft delete the socio
        $this->socioService->bajaDefinitiva($socio);
        $this->assertTrue($socio->fresh()->trashed());

        // Calling bajaDefinitiva again on already trashed socio throws LogicException
        try {
            $this->socioService->bajaDefinitiva($socio);
            $this->fail('bajaDefinitiva on trashed socio must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya se encuentra dado de baja definitiva', $e->getMessage());
        }

        // Passing integer ID of trashed socio to bajaTemporal throws ModelNotFoundException
        try {
            $this->socioService->bajaTemporal($socio->id);
            $this->fail('bajaTemporal by ID on trashed socio must throw ModelNotFoundException');
        } catch (ModelNotFoundException $e) {
            $this->assertTrue(true);
        }

        // Consistent soft-delete guard: passing the trashed model instance directly now consistently throws LogicException
        try {
            $this->socioService->bajaTemporal($socio, 'Baja temporal on trashed instance');
            $this->fail('bajaTemporal on trashed model instance must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya se encuentra dado de baja definitiva', $e->getMessage());
        }
    }

    /**
     * IntegranteService soft delete lifecycle:
     * - Cannot delete already deleted integrante.
     * - Reactivating a deleted integrante restores it and records audit.
     */
    public function test_integrante_soft_delete_lifecycle_and_rejection(): void
    {
        $socio = $this->createSocio();
        $integrante = $this->integranteService->registrar($socio, [
            'nombre_integrante'     => 'Carlos',
            'apellido_p_integrante' => 'Challenger',
            'parentesco'            => 'Hijo',
        ]);

        $this->assertNotNull($integrante->id);
        $this->assertFalse($integrante->trashed());

        // First deletion
        $this->integranteService->darDeBaja($integrante, 'Baja solicitada');
        $this->assertTrue($integrante->fresh()->trashed());

        // Second deletion must throw LogicException
        try {
            $this->integranteService->darDeBaja($integrante);
            $this->fail('darDeBaja on already trashed integrante must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya se encuentra dado de baja', $e->getMessage());
        }

        // Reactivate restores member
        $restaurado = $this->integranteService->reactivar($integrante);
        $this->assertFalse($restaurado->trashed());
    }

    /**
     * ReciboService protection against double cancellation.
     */
    public function test_recibo_cannot_be_cancelled_twice(): void
    {
        $socio = $this->createSocio();
        $recibo = Recibo::create([
            'id_socio'      => $socio->id,
            'nombre'        => $socio->nombre,
            'total'         => 500.00,
            'corte_caja'    => 0,
            'observaciones' => 'Test recibo',
        ]);

        // First cancellation
        $this->reciboService->cancelarRecibo($recibo->folio, 'Primera cancelacion');
        $this->assertStringStartsWith('[CANCELADO]', $recibo->fresh()->observaciones);

        // Second cancellation must throw LogicException
        try {
            $this->reciboService->cancelarRecibo($recibo->folio, 'Segunda cancelacion');
            $this->fail('Second cancellation must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya se encuentra cancelado', $e->getMessage());
        }
    }

    /**
     * ReciboService rejects cancellation if generated saldo_favor was already applied elsewhere.
     */
    public function test_recibo_cancellation_rejected_if_saldo_favor_consumed(): void
    {
        $socio = $this->createSocio();
        $recibo1 = Recibo::create([
            'id_socio'      => $socio->id,
            'nombre'        => $socio->nombre,
            'total'         => 1000.00,
            'corte_caja'    => 0,
            'observaciones' => 'Recibo original con saldo a favor',
        ]);

        // Simulated generated saldo_favor from recibo1, but already applied to recibo2
        $saldoFavor = SaldoFavor::create([
            'folio_recibo_origen' => $recibo1->folio,
            'saldo'               => 200.00,
            'aplicado_a'          => 999888, // Already consumed!
        ]);

        try {
            $this->reciboService->cancelarRecibo($recibo1->folio, 'Intento cancelacion con saldo consumido');
            $this->fail('Canceling receipt with consumed saldo_favor must throw LogicException');
        } catch (LogicException $e) {
            $this->assertStringContainsString('ya fue aplicado en el recibo', $e->getMessage());
        }

        // Verify recibo was not marked cancelled
        $this->assertStringStartsNotWith('[CANCELADO]', (string)$recibo1->fresh()->observaciones);
    }

    /**
     * ReciboService protection: cannot delete a charge (EstadoCuenta) that has payments (abono > 0).
     */
    public function test_eliminar_cargo_rejected_if_it_has_payments(): void
    {
        $socio = $this->createSocio();
        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha'    => now()->toDateString(),
            'concepto' => 'Mensualidad Marzo',
            'cargo'    => 1500.00,
            'abono'    => 500.00, // Has payment!
            'saldo'    => 1000.00,
        ]);

        try {
            $this->reciboService->eliminarCargoEstadoCuenta($cargo);
            $this->fail('eliminarCargoEstadoCuenta must reject charges with abonos > 0');
        } catch (LogicException $e) {
            $this->assertStringContainsString('registra abonos aplicados', $e->getMessage());
        }

        $this->assertDatabaseHas('estados_cuenta', ['id' => $cargo->id]);
    }

    // =========================================================================
    // 5. ADVANCED ADVERSARIAL EDGE CASES & INTEGRITY DEFECTS
    // =========================================================================

    /**
     * EMPIRICAL DEFECT HARDENED: Changing membership from X to X (identical keys)
     * preserves the membership row in socios_membresias without deletion.
     */
    public function test_cambiar_membresia_identical_keys_wipes_out_membership_record(): void
    {
        $socio = $this->createSocio();
        SocioMembresia::create([
            'id_socio'         => $socio->id,
            'clave_membresia'  => 'IND',
            'estado'           => 'MEN',
        ]);

        $this->assertEquals(1, SocioMembresia::where('id_socio', $socio->id)->count());

        // Changing from IND to IND
        $this->socioService->cambiarMembresia($socio, 'IND', 'IND');

        // Empirically verify that membership was preserved!
        $remaining = SocioMembresia::where('id_socio', $socio->id)->count();
        $this->assertEquals(1, $remaining, 'Identical key transition preserved the membership record');
        $this->assertEquals('IND', SocioMembresia::where('id_socio', $socio->id)->first()->clave_membresia);
    }

    /**
     * Batch execution resilience: a failing task in procesarTareasPendientesFueraDeCiclo
     * does not abort processing of subsequent valid tasks.
     */
    public function test_batch_processing_resilience_under_partial_failures(): void
    {
        $socioGood1 = $this->createSocio(['firma' => 0]);
        $socioGood2 = $this->createSocio(['firma' => 0]);

        // Task 1: Good task
        $t1 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now()->subMinutes(10),
            'payload'           => ['id_socio' => $socioGood1->id, 'habilitar' => true],
        ], $this->user->id);

        // Task 2: Bad task (invalid socio id)
        $t2 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now()->subMinutes(5),
            'payload'           => ['id_socio' => 9999999], // Does not exist
        ], $this->user->id);

        // Task 3: Good task
        $t3 = $this->tareaService->programarTarea([
            'tipo_tarea'        => TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA,
            'momento_ejecucion' => TareaProgramada::MOMENTO_FUERA_CICLO,
            'fecha_programada'  => now()->subMinutes(2),
            'payload'           => ['id_socio' => $socioGood2->id, 'habilitar' => true],
        ], $this->user->id);

        $executedCount = $this->tareaService->procesarTareasPendientesFueraDeCiclo();

        // 2 successful tasks
        $this->assertEquals(2, $executedCount);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $t1->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_FALLIDA, $t2->fresh()->estado);
        $this->assertEquals(TareaProgramada::ESTADO_EJECUTADA, $t3->fresh()->estado);

        $this->assertEquals(1, $socioGood1->fresh()->firma);
        $this->assertEquals(1, $socioGood2->fresh()->firma);
    }

    /**
     * AuditoriaService payload sanitization for 10,000+ byte strings.
     */
    public function test_auditoria_string_truncation_boundary(): void
    {
        $longString = str_repeat('A', 15000);
        $payload = ['data' => $longString];

        $sanitizado = $this->auditoriaService->sanitizarPayload($payload);
        $this->assertEquals(10000, strlen($sanitizado['data']));
    }
}
