<?php

namespace Tests\Feature\Auditoria;

use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\User;
use App\Services\AuditoriaService;
use Exception;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class AuditoriaStressConcurrencyTest extends TestCase
{
    use DatabaseTransactions;

    private AuditoriaService $auditoriaService;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auditoriaService = app(AuditoriaService::class);
    }

    private function crearSocio(string $nombre = 'Stress', string $apellidoP = 'Concurrency', string $apellidoM = 'Challenger'): Socio
    {
        return Socio::create([
            'nombre'         => $nombre,
            'apellido_p'     => $apellidoP,
            'apellido_m'     => $apellidoM,
            'fecha_registro' => '2026-01-01',
        ]);
    }

    private function crearUsuario(string $name = 'Stress Tester'): User
    {
        return User::create([
            'name'     => $name,
            'email'    => 'stress_' . uniqid() . '@example.com',
            'password' => bcrypt('password123'),
        ]);
    }

    /**
     * Test 1: Rollback atomicity under nested transactions (MySQL Savepoints).
     */
    public function test_rollback_atomicity_nested_transactions_savepoints(): void
    {
        $socio = $this->crearSocio('Savepoint', 'Alfa', 'Test');
        $idA = 'NESTED-A-' . uniqid();
        $idB = 'NESTED-B-' . uniqid();
        $idC = 'NESTED-C-' . uniqid();

        // Nivel 1: Outer transaction
        DB::beginTransaction();
        try {
            // Movement A at Level 1
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
                entidadTipo: 'Socio',
                entidadId: $idA,
                idSocio: $socio->id,
                departamento: MovimientoAuditoria::DEPTO_SISTEMAS
            );

            // Nivel 2: Nested transaction (creates SAVEPOINT trans2)
            DB::beginTransaction();
            try {
                // Movement B at Level 2
                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
                    entidadTipo: 'SocioCuota',
                    entidadId: $idB,
                    idSocio: $socio->id,
                    departamento: MovimientoAuditoria::DEPTO_SISTEMAS
                );

                // Simulate failure inside inner transaction
                throw new Exception('Fallo simulado en transaccion anidada.');
            } catch (Exception $innerException) {
                // Rollback Level 2 (ROLLBACK TO SAVEPOINT trans2)
                DB::rollBack();
            }

            // Movement C at Level 1 after inner rollback
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_DESACTIVACION_FIRMA,
                entidadTipo: 'Socio',
                entidadId: $idC,
                idSocio: $socio->id,
                departamento: MovimientoAuditoria::DEPTO_SISTEMAS
            );

            // Commit Level 1
            DB::commit();
        } catch (\Throwable $t) {
            DB::rollBack();
            throw $t;
        }

        // Assert: Movement A and C exist; Movement B was discarded by savepoint rollback!
        $this->assertDatabaseHas('movimientos_auditoria', [
            'entidad_id' => $idA,
            'id_socio'   => $socio->id,
        ]);

        $this->assertDatabaseMissing('movimientos_auditoria', [
            'entidad_id' => $idB,
            'id_socio'   => $socio->id,
        ]);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'entidad_id' => $idC,
            'id_socio'   => $socio->id,
        ]);
    }

    /**
     * Test 2: Rollback atomicity when an outer business transaction aborts.
     * Inner audit commit must NOT prevent full rollback when the outer transaction fails.
     */
    public function test_rollback_atomicity_outer_transaction_discards_all_audits(): void
    {
        $socio = $this->crearSocio('OuterAbort', 'Beta', 'Test');
        $id1 = 'OUTER-1-' . uniqid();
        $id2 = 'OUTER-2-' . uniqid();

        try {
            DB::transaction(function () use ($socio, $id1, $id2) {
                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
                    entidadTipo: 'Socio',
                    entidadId: $id1,
                    idSocio: $socio->id,
                    departamento: MovimientoAuditoria::DEPTO_RECEPCION
                );

                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: MovimientoAuditoria::TIPO_REGISTRO_INTEGRANTE,
                    entidadTipo: 'IntegrantesSocio',
                    entidadId: $id2,
                    idSocio: $socio->id,
                    departamento: MovimientoAuditoria::DEPTO_RECEPCION
                );

                throw new Exception('Error crítico en el proceso de negocio: abortar todo.');
            });
        } catch (Exception $e) {
            $this->assertEquals('Error crítico en el proceso de negocio: abortar todo.', $e->getMessage());
        }

        $this->assertDatabaseMissing('movimientos_auditoria', ['entidad_id' => $id1]);
        $this->assertDatabaseMissing('movimientos_auditoria', ['entidad_id' => $id2]);
    }

    /**
     * Test 3: Failure during audit registration rolls back preceding business mutations.
     * Guarantees that business actions are never committed without their audit record.
     */
    public function test_failure_in_audit_registration_rolls_back_business_action(): void
    {
        $socioUnico = 'Socio_NoAudited_' . uniqid();

        try {
            DB::transaction(function () use ($socioUnico) {
                $socio = Socio::create([
                    'nombre'         => $socioUnico,
                    'apellido_p'     => 'FalloAudit',
                    'apellido_m'     => 'Rollback',
                    'fecha_registro' => '2026-01-01',
                ]);

                // Invalid movement type intentionally causes AuditoriaService to throw
                $this->auditoriaService->registrarMovimiento(
                    tipoMovimiento: 'TIPO_INVENTADO_NO_EXISTENTE',
                    entidadTipo: 'Socio',
                    entidadId: $socio->id,
                    idSocio: $socio->id
                );
            });
            $this->fail('Se esperaba una excepción InvalidArgumentException.');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('no es válido', $e->getMessage());
        }

        // Business mutation must be rolled back!
        $this->assertDatabaseMissing('socios', ['nombre' => $socioUnico]);
    }

    /**
     * Test 4: Concurrency & High-Throughput Batch Stress Test.
     * Rapid ingestion of 100 diverse audit events in sequence.
     */
    public function test_concurrency_rapid_high_throughput_insertion(): void
    {
        $socio = $this->crearSocio('Throughput', 'Runner', 'Stress');
        $user = $this->crearUsuario('Throughput Operator');
        $batchSize = 100;
        $uniquePrefix = 'THROUGHPUT-' . uniqid() . '-';

        $tipos = MovimientoAuditoria::TIPOS_VALIDOS;
        $tiposCount = count($tipos);

        $insertedIds = [];

        $startTime = microtime(true);
        for ($i = 0; $i < $batchSize; $i++) {
            $tipo = $tipos[$i % $tiposCount];
            $entidadId = $uniquePrefix . $i;

            $mov = $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: $tipo,
                entidadTipo: 'StressEntity',
                entidadId: $entidadId,
                idSocio: $socio->id,
                socioNombre: 'Throughput Runner',
                idUsuario: $user->id,
                usuarioNombre: $user->name,
                departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
                origen: ($i % 2 === 0) ? MovimientoAuditoria::ORIGEN_MANUAL : MovimientoAuditoria::ORIGEN_PROGRAMADO,
                datosAnteriores: ['index' => $i, 'payload' => str_repeat('X', 50)],
                datosNuevos: ['index' => $i, 'status' => 'COMPLETED', 'timestamp' => microtime(true)],
                descripcion: "Batch item {$i} for stress test"
            );

            $insertedIds[] = $mov->id;
        }
        $elapsed = microtime(true) - $startTime;

        $this->assertCount($batchSize, $insertedIds);
        $this->assertGreaterThan(0, $elapsed);

        // Verify all IDs are strictly positive and monotonically increasing
        for ($k = 1; $k < count($insertedIds); $k++) {
            $this->assertGreaterThan($insertedIds[$k - 1], $insertedIds[$k]);
        }

        // Query verification via scopes
        $records = MovimientoAuditoria::porSocio($socio->id)->recientes($batchSize)->get();
        $this->assertCount($batchSize, $records);

        // Composite index verification
        $byTipo = MovimientoAuditoria::porTipo($tipos[0])->where('id_socio', $socio->id)->get();
        $this->assertNotEmpty($byTipo);
    }

    /**
     * Test 5: Foreign Key ON DELETE SET NULL preserves audit trail when Socio is deleted.
     */
    public function test_foreign_key_set_null_on_socio_hard_delete_preserves_audit_snapshot(): void
    {
        $socio = $this->crearSocio('Eliminable', 'Socio', 'HardDelete');
        $entidadId = 'FK-SOCIO-' . uniqid();

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO,
            entidadTipo: 'Socio',
            entidadId: $entidadId,
            idSocio: $socio->id,
            socioNombre: 'Eliminable Socio HardDelete',
            departamento: MovimientoAuditoria::DEPTO_RECEPCION,
            datosAnteriores: ['estado' => 'ACT'],
            datosNuevos: ['estado' => 'BAJA']
        );

        $movId = $mov->id;

        // Hard delete socio directly in DB table
        DB::table('socios')->where('id', $socio->id)->delete();

        // Refresh audit record from DB
        $movActualizado = MovimientoAuditoria::withoutEvents(function () use ($movId) {
            return MovimientoAuditoria::find($movId);
        });

        $this->assertNotNull($movActualizado, 'El registro de auditoría nunca debe eliminarse en cascada.');
        $this->assertNull($movActualizado->id_socio, 'id_socio debe pasar a NULL por ON DELETE SET NULL.');
        $this->assertEquals('Eliminable Socio HardDelete', $movActualizado->socio_nombre, 'socio_nombre debe permanecer intacto.');
        $this->assertEquals(['estado' => 'ACT'], $movActualizado->datos_anteriores);
        $this->assertEquals(['estado' => 'BAJA'], $movActualizado->datos_nuevos);
    }

    /**
     * Test 6: Foreign Key ON DELETE SET NULL preserves audit trail when User is deleted.
     */
    public function test_foreign_key_set_null_on_user_hard_delete_preserves_actor_name(): void
    {
        $user = $this->crearUsuario('Operador Eliminable');
        $entidadId = 'FK-USER-' . uniqid();

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_FIRMA,
            entidadTipo: 'Socio',
            entidadId: $entidadId,
            idUsuario: $user->id,
            usuarioNombre: 'Operador Eliminable',
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS
        );

        $movId = $mov->id;

        // Hard delete user in DB table
        DB::table('users')->where('id', $user->id)->delete();

        // Refresh audit record
        $movActualizado = MovimientoAuditoria::find($movId);

        $this->assertNotNull($movActualizado);
        $this->assertNull($movActualizado->id_usuario);
        $this->assertEquals('Operador Eliminable', $movActualizado->usuario_nombre);
    }

    /**
     * Test 7: Strict Immutability of MovimientoAuditoria instances.
     */
    public function test_immutability_strictness_blocks_updates_and_deletes(): void
    {
        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CANCELACION_RECIBO,
            entidadTipo: 'Recibo',
            entidadId: 'REC-IMMUTABLE-' . uniqid(),
            departamento: MovimientoAuditoria::DEPTO_RECEPCION
        );

        // Attempt update -> Expect RuntimeException
        try {
            $mov->update(['usuario_nombre' => 'HackerMod']);
            $this->fail('Se esperaba RuntimeException al intentar actualizar un MovimientoAuditoria.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('inmutables', $e->getMessage());
        }

        // Verify DB value was not altered
        $fresh = MovimientoAuditoria::find($mov->id);
        $this->assertEquals('Sistema / Queue Job', $fresh->usuario_nombre);
        $this->assertNotEquals('HackerMod', $fresh->usuario_nombre);

        // Attempt delete -> Expect RuntimeException
        try {
            $mov->delete();
            $this->fail('Se esperaba RuntimeException al intentar eliminar un MovimientoAuditoria.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('inmutables', $e->getMessage());
        }

        // Verify record still exists in DB
        $this->assertDatabaseHas('movimientos_auditoria', ['id' => $mov->id]);
    }

    /**
     * Test 8: Extreme Payload Sanitization with 4-byte UTF-8, depth limit, and redactions.
     */
    public function test_extreme_payload_sanitization_depth_and_utf8mb4(): void
    {
        $deepData = [];
        $ptr = &$deepData;
        for ($level = 0; $level < 10; $level++) {
            $ptr['level_' . $level] = [];
            $ptr = &$ptr['level_' . $level];
        }
        $ptr['deep_key'] = 'secret_deep';

        $complexPayload = [
            'emojis_4byte' => 'Club Campestre 🏌️‍♂️ ⛳ 🏆 🏊‍♀️ 🛡️ ⚡ 💥',
            'deep_tree'    => $deepData,
            'password'     => 'SuperSecret123!',
            'tarjeta'      => '4111-2222-3333-4444',
            'cvv'          => '999',
            'token'        => 'bearer-xyz-1234567890',
            'giant_string' => str_repeat('A', 30000),
        ];

        $mov = $this->auditoriaService->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_CAMBIO_TIPO_MEMBRESIA,
            entidadTipo: 'SocioMembresia',
            entidadId: 'PAYLOAD-STRESS-' . uniqid(),
            departamento: MovimientoAuditoria::DEPTO_SISTEMAS,
            datosAnteriores: $complexPayload,
            datosNuevos: ['status' => 'OK', 'clean' => true]
        );

        $this->assertInstanceOf(MovimientoAuditoria::class, $mov);

        // Assert redactions
        $this->assertEquals('[REDACTED]', $mov->datos_anteriores['password']);
        $this->assertEquals('[REDACTED]', $mov->datos_anteriores['tarjeta']);
        $this->assertEquals('[REDACTED]', $mov->datos_anteriores['cvv']);
        $this->assertEquals('[REDACTED]', $mov->datos_anteriores['token']);

        // Assert string truncation
        $this->assertEquals(10000, strlen($mov->datos_anteriores['giant_string']));

        // Assert 4-byte utf8mb4 emoji preservation
        $this->assertStringContainsString('🏌️‍♂️', $mov->datos_anteriores['emojis_4byte']);
        $this->assertStringContainsString('🏆', $mov->datos_anteriores['emojis_4byte']);

        // Assert depth limiter was triggered
        $level0 = $mov->datos_anteriores['deep_tree'];
        $curr = $level0;
        $depthCount = 0;
        while (is_array($curr) && !isset($curr['_alerta'])) {
            $keys = array_keys($curr);
            if (empty($keys)) break;
            $curr = $curr[$keys[0]];
            $depthCount++;
        }
        $this->assertArrayHasKey('_alerta', $curr);
        $this->assertEquals('[LIMITE_PROFUNDIDAD_ALCANZADO]', $curr['_alerta']);
    }
}
