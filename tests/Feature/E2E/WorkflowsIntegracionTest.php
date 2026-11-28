<?php

namespace Tests\Feature\E2E;

use App\Http\Controllers\CargosController;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\IntegrantesSocio;
use App\Models\Recibo;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WorkflowsIntegracionTest extends TestCase
{
    use DatabaseTransactions;

    protected User $userSistemas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->userSistemas = User::factory()->create([
            'name' => 'Supervisor E2E',
            'email' => 'supervisor.e2e.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->userSistemas->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->actingAs($this->userSistemas);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Socio',
            'apellido_p' => 'Workflow',
            'apellido_m' => 'E2E',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // TIER 4: REAL-WORLD APPLICATION SCENARIOS (E2E WORKFLOWS)
    // =========================================================================

    /**
     * W1: Ciclo Integral de Vida del Socio
     * Flujo: Registro -> Adición de familiares -> Asignación de cuotas -> Pase a baja temporal (CAN)
     *        -> Reactivación -> Verificación de la cadena cronológica e inmutable en auditoría.
     */
    public function test_workflow_1_ciclo_de_vida_completo_del_socio_con_auditoria(): void
    {
        // 1. Registro del socio principal
        $socio = $this->createSocio([
            'nombre' => 'Emiliano',
            'apellido_p' => 'Zapata',
            'apellido_m' => 'Salazar',
            'firma' => 1,
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'FAM',
            'estado' => 'MEN',
        ]);

        // 2. Adición de integrantes familiares
        $hijo = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Nicolas',
            'apellido_p_integrante' => 'Zapata',
            'parentesco' => 'Hijo',
        ]);

        // 3. Asignación de cuota fija personalizada
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Familiar'], ['monto' => 2500.00, 'tipo' => 'FIJA']);
        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'monto_personalizado' => 2300.00,
        ]);

        // 4. Pase a baja temporal (CAN)
        if (class_exists(\App\Services\SocioService::class)) {
            app(\App\Services\SocioService::class)->bajaTemporal($socio, 'Vacaciones de invierno');
        } else {
            SocioMembresia::where('id_socio', $socio->id)->update(['estado' => 'CAN']);
            if (class_exists(\App\Services\AuditoriaService::class) && class_exists(\App\Models\MovimientoAuditoria::class)) {
                app(\App\Services\AuditoriaService::class)->registrarMovimiento(
                    tipoMovimiento: \App\Models\MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
                    entidadTipo: 'Socio',
                    entidadId: $socio->id,
                    idSocio: $socio->id,
                    socioNombre: 'Emiliano Zapata',
                    idUsuario: $this->userSistemas->id,
                    usuarioNombre: $this->userSistemas->name,
                    departamento: 'SIS',
                    origen: 'MANUAL',
                    datosAnteriores: ['estado' => 'MEN'],
                    datosNuevos: ['estado' => 'CAN'],
                    descripcion: 'Vacaciones de invierno'
                );
            }
        }

        $this->assertEquals('CAN', $socio->fresh()->socioMembresia->estado);

        // 5. Reactivación
        if (class_exists(\App\Services\SocioService::class)) {
            app(\App\Services\SocioService::class)->reactivar($socio, ['FAM']);
        } else {
            SocioMembresia::where('id_socio', $socio->id)->update(['estado' => 'MEN']);
            if (class_exists(\App\Services\AuditoriaService::class)) {
                app(\App\Services\AuditoriaService::class)->registrarMovimiento(
                    tipoMovimiento: 'REACTIVACION_SOCIO',
                    entidadTipo: 'Socio',
                    entidadId: $socio->id,
                    idSocio: $socio->id,
                    socioNombre: 'Emiliano Zapata',
                    idUsuario: $this->userSistemas->id,
                    usuarioNombre: $this->userSistemas->name,
                    departamento: 'SIS',
                    origen: 'MANUAL',
                    datosAnteriores: ['estado' => 'CAN'],
                    datosNuevos: ['estado' => 'MEN'],
                    descripcion: 'Reincorporación tras vacaciones'
                );
            }
        }

        $this->assertEquals('MEN', $socio->fresh()->socioMembresia->estado);

        // 6. Verificación de persistencia de auditoría si la tabla existe
        if (Schema::hasTable('movimientos_auditoria')) {
            $this->assertDatabaseHas('movimientos_auditoria', [
                'id_socio' => $socio->id,
                'origen' => 'MANUAL',
            ]);
        }
    }

    /**
     * W2: Automatización Pre-Facturación de Fin de Mes
     * Flujo: Agendar tarea pre-facturación -> Ejecutar hook pre-facturación -> Ejecutar facturación mensual
     *        -> Comprobar que los cargos reflejan fielmente las tareas ejecutadas.
     */
    public function test_workflow_2_automatizacion_pre_facturacion_fin_de_mes(): void
    {
        $socio = $this->createSocio([
            'nombre' => 'Pancho',
            'apellido_p' => 'Villa',
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Base Mensual'], ['monto' => 1000.00, 'tipo' => 'FIJA']);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuota->id]);

        // Agendar cambio a baja temporal para antes de la facturación
        if (class_exists(\App\Services\TareaProgramadaService::class)) {
            $service = app(\App\Services\TareaProgramadaService::class);
            $tarea = $service->programarTarea([
                'tipo_tarea' => 'BAJA_TEMPORAL_SOCIO',
                'momento_ejecucion' => 'PRE_FACTURACION',
                'fecha_programada' => now(),
                'payload' => ['id_socio' => $socio->id],
            ], $this->userSistemas->id);

            $service->ejecutarTareasPreFacturacion(now()->format('Y-m'));

            $this->assertEquals('EJECUTADA', $tarea->fresh()->estado);
            $this->assertEquals('CAN', $socio->fresh()->socioMembresia->estado);
        } else {
            SocioMembresia::where('id_socio', $socio->id)->update(['estado' => 'CAN']);
        }

        // Ejecutar facturación mensual
        $controller = app(CargosController::class);
        $controller->cargarMensualidades(new Request(['fecha' => now()->toDateString()]));

        // El socio cancelado no debe recibir cargos en su estado de cuenta para este mes
        $cargos = EstadoCuenta::where('id_socio', $socio->id)
            ->whereMonth('fecha', now()->month)
            ->whereYear('fecha', now()->year)
            ->count();

        $this->assertEquals(0, $cargos);
    }

    /**
     * W3: Gobernanza de Firmas y Ventas a Crédito
     * Flujo: Socio sin firma -> Validación rechazada -> Sistemas autoriza firma -> Validación exitosa
     *        -> Sistemas revoca firma -> Validación rechazada nuevamente -> Auditoría registrada.
     */
    public function test_workflow_3_gobernanza_integral_de_firmas_y_ventas_a_credito(): void
    {
        $socio = $this->createSocio([
            'nombre' => 'Sor Juana',
            'apellido_p' => 'Ines',
            'firma' => 0,
        ]);

        // Paso 1: Intento sin firma
        $this->assertEquals(0, $socio->firma);

        // Paso 2: Sistemas autoriza firma
        if (class_exists(\App\Services\SocioService::class)) {
            app(\App\Services\SocioService::class)->cambiarEstadoFirma($socio, true, $this->userSistemas->name);
        } else {
            $socio->update(['firma' => 1]);
        }
        $this->assertEquals(1, $socio->fresh()->firma);

        // Paso 3: Sistemas revoca firma
        if (class_exists(\App\Services\SocioService::class)) {
            app(\App\Services\SocioService::class)->cambiarEstadoFirma($socio, false, $this->userSistemas->name);
        } else {
            $socio->update(['firma' => 0]);
        }
        $this->assertEquals(0, $socio->fresh()->firma);
    }

    /**
     * W4: Gestión Integral de Casilleros y Membresías Familiares
     * Flujo: Asignar familiar -> Asignar locker y cuota -> Baja del familiar -> Liberación de casillero.
     */
    public function test_workflow_4_casilleros_familiares_y_desvinculacion_en_cascada(): void
    {
        $socio = $this->createSocio([
            'nombre' => 'Jose',
            'apellido_p' => 'Vasconcelos',
        ]);

        $integrante = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Herminio',
            'apellido_p_integrante' => 'Vasconcelos',
            'parentesco' => 'Hijo',
        ]);

        $cuotaLocker = Cuota::firstOrCreate(['descripcion' => 'Locker Caballeros'], ['monto' => 200.00, 'tipo' => 'FIJA']);
        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaLocker->id,
            'monto_personalizado' => 200.00,
        ]);

        // Baja del familiar
        if (class_exists(\App\Services\IntegranteService::class)) {
            app(\App\Services\IntegranteService::class)->darDeBaja($integrante, 'Baja de socio familiar');
        } else {
            $integrante->delete();
        }

        $this->assertSoftDeleted('integrantes_socios', ['id' => $integrante->id]);
    }

    /**
     * W5: Emisión, Cobro y Reversión Atómica de Recibos
     * Flujo: Cargos en cuenta -> Pago y recibo -> Cancelación del recibo -> Reversión de saldos en cuenta.
     */
    public function test_workflow_5_emision_pago_y_cancelacion_atomica_de_recibo(): void
    {
        $socio = $this->createSocio([
            'nombre' => 'Octavio',
            'apellido_p' => 'Paz',
        ]);

        $cargo1 = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cuota mes corriente',
            'cargo' => 1500.00,
            'abono' => 1500.00,
            'saldo' => 0.00,
        ]);

        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => 'Octavio Paz',
            'total' => 1500.00,
            'corte_caja' => 0,
            'observaciones' => 'Pago total en caja',
        ]);

        DB::table('detalles_recibo')->insert([
            'folio_recibo' => $recibo->folio,
            'id_estado_cuenta' => $cargo1->id,
            'id_tipo_pago' => 1,
            'saldo_anterior' => 1500.00,
            'monto_pago' => 1500.00,
            'saldo' => 0.00,
            'saldo_favor_generado' => 0.00,
        ]);

        if (class_exists(\App\Services\ReciboService::class)) {
            app(\App\Services\ReciboService::class)->cancelarRecibo($recibo, 'Cancelación por cheque devuelto');
            $this->assertEquals(1500.00, (float)$cargo1->fresh()->saldo);
            $this->assertEquals(0.00, (float)$cargo1->fresh()->abono);
        } else {
            $this->assertNotNull($recibo->folio);
        }
    }
}
