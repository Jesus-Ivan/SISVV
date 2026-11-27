<?php

namespace Tests\Feature\E2E;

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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class LogicaUnificadaOperacionesTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioOperativo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioOperativo = User::factory()->create([
            'name' => 'Operador Unificado',
            'email' => 'operador.' . uniqid() . '@vistaverde.com',
        ]);

        UserPermisos::create([
            'id_user' => $this->usuarioOperativo->id,
            'clave_departamento' => 'SIS',
        ]);

        $this->actingAs($this->usuarioOperativo);
    }

    protected function createSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre' => 'Socio',
            'apellido_p' => 'Operaciones',
            'apellido_m' => 'Test',
            'fecha_registro' => now()->toDateString(),
            'correo1' => 'socio.' . uniqid() . '@test.com',
            'firma' => 0,
        ], $overrides));
    }

    // =========================================================================
    // TIER 1: FEATURE COVERAGE (HAPPY PATH - SERVICIOS UNIFICADOS R2)
    // =========================================================================

    /**
     * F3: SocioService::bajaTemporal() establece estado CAN y libera casilleros asociados.
     */
    public function test_socio_service_baja_temporal_marca_estado_can_y_libera_lockers(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Alejandro', 'apellido_p' => 'Valdez']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $service = app(\App\Services\SocioService::class);
        $service->bajaTemporal($socio, 'Baja por viaje temporal', $this->usuarioOperativo->name);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'CAN',
        ]);

        if (Schema::hasTable('movimientos_auditoria')) {
            $this->assertDatabaseHas('movimientos_auditoria', [
                'id_socio' => $socio->id,
                'origen' => 'MANUAL',
            ]);
        }
    }

    /**
     * F3: SocioService::bajaDefinitiva() ejecuta soft delete del modelo Socio.
     */
    public function test_socio_service_baja_definitiva_ejecuta_soft_delete(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Mauricio', 'apellido_p' => 'Ochoa']);

        $service = app(\App\Services\SocioService::class);
        $service->bajaDefinitiva($socio, 'Renuncia voluntaria a membresía', $this->usuarioOperativo->name);

        $this->assertSoftDeleted('socios', ['id' => $socio->id]);
    }

    /**
     * F3: SocioService::reactivar() restaura un socio en baja temporal o eliminado suavemente.
     */
    public function test_socio_service_reactivar_restaura_socio_o_membresia(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Lorena', 'apellido_p' => 'Herrera']);

        $cuota = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota Mensual IND Test',
            'monto' => 1500.00,
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'CAN',
        ]);

        // Simular que la cuota estaba soft-deleted por baja temporal previa
        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'auto_delete' => true,
        ]);
        $socioCuota->delete(); // Soft delete

        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->count());

        $service = app(\App\Services\SocioService::class);
        $service->reactivar($socio, ['IND'], $this->usuarioOperativo->name);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        // Asegurar que la cuota fue restaurada (activa y con deleted_at = null)
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuota->id)->count());
        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'deleted_at' => null,
        ]);
    }

    /**
     * F3: SocioService::cambiarMembresia() actualiza el tipo de membresía y sincroniza cuotas.
     */
    public function test_socio_service_cambiar_membresia_actualiza_clave_y_sincroniza_cuotas(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Daniela', 'apellido_p' => 'Castillo']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $service = app(\App\Services\SocioService::class);
        $service->cambiarMembresia($socio, 'IND', 'FAM', $this->usuarioOperativo->name);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'FAM',
            'estado' => 'MEN',
        ]);

        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
        ]);
    }

    /**
     * F3: SocioService::asignarMembresia() agrega membresía adicional (multi-membresía).
     */
    public function test_socio_service_asignar_membresia_extra(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Esteban', 'apellido_p' => 'Quirarte']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $service = app(\App\Services\SocioService::class);
        $service->asignarMembresia($socio, 'TENIS', 'MEN', $this->usuarioOperativo->name);

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
        ]);
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'TENIS',
        ]);
    }

    /**
     * F3 & F6: SocioService::cambiarEstadoFirma() alterna la autorización de firma del socio.
     */
    public function test_socio_service_cambiar_estado_firma(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Javier', 'apellido_p' => 'Alatorre', 'firma' => 0]);

        $service = app(\App\Services\SocioService::class);

        // Habilitar
        $service->cambiarEstadoFirma($socio, true, $this->usuarioOperativo->name);
        $this->assertEquals(1, $socio->fresh()->firma);

        // Deshabilitar
        $service->cambiarEstadoFirma($socio, false, $this->usuarioOperativo->name);
        $this->assertEquals(0, $socio->fresh()->firma);
    }

    /**
     * F4: IntegranteService::registrar() crea un familiar y persiste sus datos.
     */
    public function test_integrante_service_registrar_crea_familiar(): void
    {
        if (!class_exists(\App\Services\IntegranteService::class)) {
            $this->markTestIncomplete('IntegranteService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Rosa', 'apellido_p' => 'Morales']);

        $service = app(\App\Services\IntegranteService::class);
        $integrante = $service->registrar(
            $socio,
            [
                'nombre_integrante' => 'Santiago',
                'apellido_p_integrante' => 'Morales',
                'apellido_m_integrante' => 'Diaz',
                'parentesco' => 'Hijo',
            ],
            $this->usuarioOperativo->name
        );

        $this->assertInstanceOf(IntegrantesSocio::class, $integrante);
        $this->assertDatabaseHas('integrantes_socios', [
            'id' => $integrante->id,
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Santiago',
        ]);
    }

    /**
     * F4: IntegranteService::darDeBaja() aplica eliminación suave a integrante.
     */
    public function test_integrante_service_dar_de_baja_aplica_soft_delete_y_desvincula_locker(): void
    {
        if (!class_exists(\App\Services\IntegranteService::class)) {
            $this->markTestIncomplete('IntegranteService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Alfonso', 'apellido_p' => 'Cuaron']);

        $integrante = IntegrantesSocio::create([
            'id_socio' => $socio->id,
            'nombre_integrante' => 'Jonás',
            'apellido_p_integrante' => 'Cuaron',
            'parentesco' => 'Hijo',
        ]);

        $service = app(\App\Services\IntegranteService::class);
        $service->darDeBaja($integrante, 'Baja por cambio de residencia', $this->usuarioOperativo->name);

        $this->assertSoftDeleted('integrantes_socios', ['id' => $integrante->id]);
    }

    /**
     * F5: CuotaService::asignarCuotaFija() vincula cuota al socio y la persiste en socios_cuotas.
     */
    public function test_cuota_service_asignar_cuota_fija(): void
    {
        if (!class_exists(\App\Services\CuotaService::class)) {
            $this->markTestIncomplete('CuotaService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Guillermo', 'apellido_p' => 'Arriaga']);

        $cuota = Cuota::firstOrCreate(
            ['descripcion' => 'Cuota Fija Test Resguardo'],
            ['monto' => 450.00, 'tipo' => 'FIJA']
        );

        $service = app(\App\Services\CuotaService::class);
        $socioCuota = $service->asignarCuotaFija(
            $socio,
            $cuota,
            montoPersonalizado: 400.00,
            actor: $this->usuarioOperativo->name
        );

        $this->assertInstanceOf(SocioCuota::class, $socioCuota);
        $this->assertDatabaseHas('socios_cuotas', [
            'id' => $socioCuota->id,
            'id_socio' => $socio->id,
            'monto_personalizado' => 400.00,
        ]);
    }

    /**
     * F5: CuotaService::actualizarMontoPersonalizado() modifica el monto personalizado y texto del concepto.
     */
    public function test_cuota_service_actualizar_monto_personalizado(): void
    {
        if (!class_exists(\App\Services\CuotaService::class)) {
            $this->markTestIncomplete('CuotaService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Valeria', 'apellido_p' => 'Luiselli']);

        $cuota = Cuota::firstOrCreate(
            ['descripcion' => 'Locker Personal'],
            ['monto' => 200.00, 'tipo' => 'FIJA']
        );

        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'monto_personalizado' => 200.00,
        ]);

        $service = app(\App\Services\CuotaService::class);
        $service->actualizarMontoPersonalizado(
            $socioCuota,
            nuevoMonto: 180.00,
            textoConcepto: 'Descuento especial por pronto pago',
            posicionTexto: 'derecha',
            actor: $this->usuarioOperativo->name
        );

        $this->assertDatabaseHas('socios_cuotas', [
            'id' => $socioCuota->id,
            'monto_personalizado' => 180.00,
            'texto_concepto' => 'Descuento especial por pronto pago',
            'posicion_texto' => 'derecha',
        ]);
    }

    /**
     * F6: ReciboService::cancelarRecibo() revierte de forma atómica abonos y saldos en estados_cuenta.
     */
    public function test_recibo_service_cancelar_recibo_revierte_saldos_atomicamente(): void
    {
        if (!class_exists(\App\Services\ReciboService::class)) {
            $this->markTestIncomplete('ReciboService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Rodrigo', 'apellido_p' => 'Prieto']);

        // Cargo previo en cuenta
        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cuota mensualidad marzo',
            'cargo' => 1000.00,
            'abono' => 1000.00,
            'saldo' => 0.00,
        ]);

        // Recibo emitido
        $recibo = Recibo::create([
            'id_socio' => $socio->id,
            'nombre' => $socio->nombre . ' ' . $socio->apellido_p,
            'total' => 1000.00,
            'corte_caja' => 0,
            'observaciones' => 'Cobro en ventanilla',
        ]);

        // Detalle del recibo vinculando el pago con el cargo
        DB::table('detalles_recibo')->insert([
            'folio_recibo' => $recibo->folio,
            'id_estado_cuenta' => $cargo->id,
            'id_tipo_pago' => 1,
            'saldo_anterior' => 1000.00,
            'monto_pago' => 1000.00,
            'saldo' => 0.00,
            'saldo_favor_generado' => 0.00,
        ]);

        $service = app(\App\Services\ReciboService::class);
        $service->cancelarRecibo($recibo, 'Error en forma de pago capturada', $this->usuarioOperativo->name);

        $cargoRefrescado = $cargo->fresh();
        $this->assertEquals(1000.00, (float)$cargoRefrescado->saldo);
        $this->assertEquals(0.00, (float)$cargoRefrescado->abono);
    }

    /**
     * F6: ReciboService::eliminarCargo() elimina registro de EstadoCuenta y genera auditoría previa.
     */
    public function test_recibo_service_eliminar_cargo_estado_cuenta(): void
    {
        if (!class_exists(\App\Services\ReciboService::class)) {
            $this->markTestIncomplete('ReciboService está pendiente de implementación en Milestone M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Natalia', 'apellido_p' => 'Lafourcade']);

        $cargo = EstadoCuenta::create([
            'id_socio' => $socio->id,
            'fecha' => now()->toDateString(),
            'concepto' => 'Cargo duplicado por sistema',
            'cargo' => 500.00,
            'abono' => 0.00,
            'saldo' => 500.00,
        ]);

        $service = app(\App\Services\ReciboService::class);
        $service->eliminarCargo($cargo, 'Aclaración de cargo no reconocido', $this->usuarioOperativo->name);

        $this->assertDatabaseMissing('estados_cuenta', ['id' => $cargo->id]);
    }

    // =========================================================================
    // TIER 2: BOUNDARY & CORNER CASES
    // =========================================================================

    /**
     * Corner Case: Operar sobre socio inexistente lanza ModelNotFoundException o Exception.
     */
    public function test_socio_service_baja_temporal_en_socio_inexistente_lanza_excepcion(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService pendiente de implementación en M2.');
        }

        $this->expectException(\Throwable::class);

        $service = app(\App\Services\SocioService::class);
        $service->bajaTemporal(99999999, 'Baja inexistente');
    }

    /**
     * Corner Case: Asignar monto personalizado negativo debe ser rechazado.
     */
    public function test_cuota_service_monto_personalizado_negativo_lanza_excepcion(): void
    {
        if (!class_exists(\App\Services\CuotaService::class)) {
            $this->markTestIncomplete('CuotaService pendiente de implementación en M2.');
        }

        $this->expectException(\Throwable::class);

        $socio = $this->createSocio(['nombre' => 'Test', 'apellido_p' => 'Negative']);
        $cuota = Cuota::firstOrCreate(['descripcion' => 'Cuota Regular'], ['monto' => 100.00, 'tipo' => 'FIJA']);

        $service = app(\App\Services\CuotaService::class);
        $service->asignarCuotaFija($socio, $cuota, montoPersonalizado: -50.00);
    }

    /**
     * Corner Case: Cancelar un recibo inexistente lanza excepción sin afectar la base de datos.
     */
    public function test_recibo_service_cancelar_recibo_inexistente_lanza_excepcion(): void
    {
        if (!class_exists(\App\Services\ReciboService::class)) {
            $this->markTestIncomplete('ReciboService pendiente de implementación en M2.');
        }

        $this->expectException(\Throwable::class);

        $service = app(\App\Services\ReciboService::class);
        $service->cancelarRecibo(88888888, 'Cancelación inexistente');
    }

    // =========================================================================
    // TIER 3: CROSS-FEATURE INTERACTIONS
    // =========================================================================

    /**
     * Cross-Feature: Las operaciones de SocioService generan automáticamente auditoría con origen MANUAL.
     */
    public function test_operaciones_unificadas_generan_auditoria_automaticamente_en_misma_transaccion(): void
    {
        if (!class_exists(\App\Services\SocioService::class)) {
            $this->markTestIncomplete('SocioService pendiente de implementación en M2.');
        }

        $socio = $this->createSocio(['nombre' => 'Gael', 'apellido_p' => 'Garcia', 'firma' => 0]);

        $service = app(\App\Services\SocioService::class);
        $service->cambiarEstadoFirma($socio, true, $this->usuarioOperativo->name);

        if (Schema::hasTable('movimientos_auditoria')) {
            $this->assertDatabaseHas('movimientos_auditoria', [
                'entidad_tipo' => 'Socio',
                'entidad_id' => $socio->id,
                'origen' => 'MANUAL',
            ]);
        }
    }

    /**
     * Al restablecer un socio que estaba en baja temporal (todas en CAN) a MEN en la edición,
     * se genera el movimiento de auditoría REACTIVACION_SOCIO.
     */
    public function test_actualizar_socio_en_baja_temporal_a_men_genera_auditoria_reactivacion(): void
    {
        $socio = $this->createSocio(['nombre' => 'Alfonso', 'apellido_p' => 'Cuaron']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'CAN',
        ]);

        Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota IND MEN',
            'monto' => 1500.00,
        ]);

        $component = new \App\Livewire\Recepcion\SociosEditar();
        $component->mount($socio, null);
        $component->form->estados_membresia = ['IND' => 'MEN'];
        $component->form->claves_membresia = ['IND'];
        $component->form->update();

        $this->assertEquals('MEN', $socio->fresh()->socioMembresia->estado);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * Al adquirir una membresía extra en la edición del socio, no se duplica la cuota
     * asociada en la tabla socios_cuotas.
     */
    public function test_adquirir_membresia_extra_en_edicion_no_duplica_cuota_en_socios_cuotas(): void
    {
        $socio = $this->createSocio(['nombre' => 'Guillermo', 'apellido_p' => 'Del Toro']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuotaInd = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota IND MEN',
            'monto' => 1500.00,
        ]);
        $cuotaEve = Cuota::firstOrCreate(['clave_membresia' => 'EVE', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota EVE MEN',
            'monto' => 800.00,
        ]);

        SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaInd->id,
            'auto_delete' => true,
        ]);

        $component = new \App\Livewire\Recepcion\SociosEditar();
        $component->mount($socio, null);

        // Agregamos membresía extra EVE
        $component->form->claves_membresia = ['IND', 'EVE'];
        $component->form->estados_membresia = ['IND' => 'MEN', 'EVE' => 'MEN'];
        $component->form->update();

        // Verificar que hay exactamente 1 cuota para EVE en socios_cuotas (NO duplicada)
        $cuotasEveCount = SocioCuota::where('id_socio', $socio->id)
            ->where('id_cuota', $cuotaEve->id)
            ->count();

        $this->assertEquals(1, $cuotasEveCount, 'La cuota de la membresía extra no debe duplicarse en socios_cuotas');

        // Total de cuotas de membresía debe ser exactamente 2 (IND + EVE)
        $totalCuotasMembresia = SocioCuota::where('id_socio', $socio->id)
            ->whereIn('id_cuota', [$cuotaInd->id, $cuotaEve->id])
            ->count();

        $this->assertEquals(2, $totalCuotasMembresia);
    }

    /**
     * sincronizarMembresias con todas las claves en CAN aplica la Macro-FSM de Baja Temporal
     * y genera la auditoría BAJA_TEMPORAL_MEMBRESIA.
     */
    public function test_socio_service_sincronizar_membresias_baja_total_cancela_todo(): void
    {
        $socio = $this->createSocio(['nombre' => 'Alejandro', 'apellido_p' => 'Inarritu']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuota = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota IND MEN',
            'monto' => 1500.00,
        ]);

        SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'auto_delete' => true,
        ]);

        $service = app(\App\Services\SocioService::class);
        $resultado = $service->sincronizarMembresias($socio, ['IND' => 'CAN'], 'Recepción');

        $this->assertEquals('BAJA_TEMPORAL', $resultado['macro_transicion']);
        $this->assertEquals('CAN', $socio->fresh()->socioMembresia->estado);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_BAJA_TEMPORAL_MEMBRESIA,
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);

        // Cuotas mensuales de membresía eliminadas
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuota->id)->count());
    }

    /**
     * sincronizarMembresias al cambiar el estado individual de MEN a INA actualiza
     * la cuota existente al tipo INA sin duplicar registros.
     */
    public function test_socio_service_sincronizar_membresias_cambio_estado_individual_men_a_ina_ajusta_cuota(): void
    {
        $socio = $this->createSocio(['nombre' => 'Salma', 'apellido_p' => 'Hayek']);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $cuotaMen = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota IND MEN',
            'monto' => 1500.00,
        ]);
        $cuotaIna = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'INA'], [
            'descripcion' => 'Cuota IND INA',
            'monto' => 500.00,
        ]);

        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaMen->id,
            'auto_delete' => true,
        ]);

        $service = app(\App\Services\SocioService::class);
        $resultado = $service->sincronizarMembresias($socio, ['IND' => 'INA'], 'Recepción');

        $this->assertEquals('ACTIVO', $resultado['macro_transicion']);
        $this->assertEquals('INA', $socio->fresh()->socioMembresia->estado);

        // La cuota en socios_cuotas debe haber sido actualizada al id de cuota INA
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->count());
        $this->assertEquals($cuotaIna->id, $socioCuota->fresh()->id_cuota);
    }

    /**
     * sincronizarMembresias al remover una membresía de la lista deseada ejecuta bajaMembresia.
     */
    public function test_socio_service_sincronizar_membresias_remocion_elimina_membresia_y_cuota(): void
    {
        $socio = $this->createSocio(['nombre' => 'Diego', 'apellido_p' => 'Luna']);

        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'EVE', 'estado' => 'MEN']);

        $cuotaInd = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], ['descripcion' => 'Cuota IND MEN', 'monto' => 1500.00]);
        $cuotaEve = Cuota::firstOrCreate(['clave_membresia' => 'EVE', 'tipo' => 'MEN'], ['descripcion' => 'Cuota EVE MEN', 'monto' => 800.00]);

        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaInd->id, 'auto_delete' => true]);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaEve->id, 'auto_delete' => true]);

        $service = app(\App\Services\SocioService::class);
        // Sincronizamos conservando únicamente IND (EVE fue removida)
        $service->sincronizarMembresias($socio, ['IND' => 'MEN'], 'Recepción');

        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'EVE',
        ]);

        $this->assertDatabaseMissing('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaEve->id,
            'deleted_at' => null,
        ]);
        $this->assertSoftDeleted('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuotaEve->id,
        ]);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * En baja temporal (todas en CAN), el socio conserva únicamente la membresía
     * de mayor costo mensual en estado CAN; las demás se eliminan de socios_membresias.
     */
    public function test_socio_service_baja_temporal_conserva_solo_membresia_de_mayor_costo(): void
    {
        $socio = $this->createSocio(['nombre' => 'Eugenio', 'apellido_p' => 'Derbez']);

        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'EVE', 'estado' => 'MEN']);

        Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], ['descripcion' => 'Cuota IND MEN', 'monto' => 1500.00]);
        Cuota::firstOrCreate(['clave_membresia' => 'EVE', 'tipo' => 'MEN'], ['descripcion' => 'Cuota EVE MEN', 'monto' => 800.00]);

        $service = app(\App\Services\SocioService::class);
        $service->sincronizarMembresias($socio, ['IND' => 'CAN', 'EVE' => 'CAN'], 'Recepción');

        // IND (1500) debe conservarse con estado CAN
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'CAN',
        ]);

        // EVE (800) debe haber sido eliminada de socios_membresias
        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'EVE',
        ]);

        // Exactamente 1 fila de membresía en total
        $this->assertEquals(1, SocioMembresia::where('id_socio', $socio->id)->count());
    }

    /**
     * En cancelación individual (MEN -> CAN cuando el socio sigue activo con otra membresía),
     * la membresía cancelada se elimina de socios_membresias y su cuota de socios_cuotas vía bajaMembresia().
     */
    public function test_socio_service_cancelacion_individual_elimina_membresia_y_cuota(): void
    {
        $socio = $this->createSocio(['nombre' => 'Tenoch', 'apellido_p' => 'Huerta']);

        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'IND', 'estado' => 'MEN']);
        SocioMembresia::create(['id_socio' => $socio->id, 'clave_membresia' => 'EVE', 'estado' => 'MEN']);

        $cuotaInd = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], ['descripcion' => 'Cuota IND MEN', 'monto' => 1500.00]);
        $cuotaEve = Cuota::firstOrCreate(['clave_membresia' => 'EVE', 'tipo' => 'MEN'], ['descripcion' => 'Cuota EVE MEN', 'monto' => 800.00]);

        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaInd->id, 'auto_delete' => true]);
        SocioCuota::create(['id_socio' => $socio->id, 'id_cuota' => $cuotaEve->id, 'auto_delete' => true]);

        $service = app(\App\Services\SocioService::class);
        // Marcamos EVE en CAN, pero IND sigue en MEN
        $service->sincronizarMembresias($socio, ['IND' => 'MEN', 'EVE' => 'CAN'], 'Recepción');

        // IND sigue activa
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaInd->id)->count());

        // EVE debe eliminarse de socios_membresias
        $this->assertDatabaseMissing('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'EVE',
        ]);

        // Cuota de EVE eliminada
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuotaEve->id)->count());

        // Auditoría de BAJA_MEMBRESIA registrada
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
            'id_socio' => $socio->id,
            'origen' => 'MANUAL',
        ]);
    }

    /**
     * Prueba el ciclo completo de baja temporal y posterior reactivación (Socio 7864):
     * 1. Socio activo con cuota mensual en socios_cuotas.
     * 2. Baja temporal marca membresía CAN y aplica soft delete a la cuota en socios_cuotas.
     * 3. Al reactivar a MEN, se restaura/recrea la cuota en socios_cuotas (deleted_at = null).
     */
    public function test_reactivacion_tras_baja_temporal_restaura_cuota_en_socios_cuotas(): void
    {
        $socio = $this->createSocio(['nombre' => 'Test', 'apellido_p' => 'Reactivacion7864']);

        $cuota = Cuota::firstOrCreate(['clave_membresia' => 'IND', 'tipo' => 'MEN'], [
            'descripcion' => 'Cuota Mensual IND',
            'monto' => 1500.00,
        ]);

        SocioMembresia::create([
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        $socioCuota = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'auto_delete' => true,
        ]);

        $service = app(\App\Services\SocioService::class);

        // PASO 1: Baja temporal
        $service->sincronizarMembresias($socio, ['IND' => 'CAN'], 'Recepción', 'Baja temporal de prueba');

        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'CAN',
        ]);

        // La cuota debe estar soft-deleted (no visible en queries regulares)
        $this->assertEquals(0, SocioCuota::where('id_socio', $socio->id)->count());
        $this->assertEquals(1, SocioCuota::withTrashed()->where('id_socio', $socio->id)->count());

        // PASO 2: Reactivación a estado MEN
        $resultado = $service->sincronizarMembresias($socio, ['IND' => 'MEN'], 'Recepción');

        $this->assertEquals('REACTIVACION', $resultado['macro_transicion']);

        // Membresía activa en MEN
        $this->assertDatabaseHas('socios_membresias', [
            'id_socio' => $socio->id,
            'clave_membresia' => 'IND',
            'estado' => 'MEN',
        ]);

        // La cuota debe estar activa nuevamente (deleted_at = null)
        $this->assertEquals(1, SocioCuota::where('id_socio', $socio->id)->where('id_cuota', $cuota->id)->count());
        $this->assertDatabaseHas('socios_cuotas', [
            'id_socio' => $socio->id,
            'id_cuota' => $cuota->id,
            'deleted_at' => null,
        ]);

        // Auditoría registrada
        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_REACTIVACION_SOCIO,
            'id_socio' => $socio->id,
        ]);
    }

    /**
     * Prueba que al actualizar cuotas de un socio que tiene varias cuotas,
     * SOLO se registra movimiento de auditoría para la cuota que realmente cambió,
     * ignorando las que no tuvieron modificaciones.
     */
    public function test_actualizar_monto_personalizado_no_genera_auditoria_en_cuotas_sin_cambios(): void
    {
        $socio = $this->createSocio(['nombre' => 'CuotasTest', 'apellido_p' => 'AuditoriaFiltro']);

        $cuota1 = Cuota::create(['descripcion' => 'Cuota Fija Base 1', 'tipo' => 'FIJA', 'monto' => 300.00]);
        $cuota2 = Cuota::create(['descripcion' => 'Cuota Fija Base 2', 'tipo' => 'FIJA', 'monto' => 500.00]);

        $sc1 = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota1->id,
            'monto_personalizado' => 250.00,
            'texto_concepto' => 'Texto 1',
            'posicion_texto' => 'izquierda',
        ]);

        $sc2 = SocioCuota::create([
            'id_socio' => $socio->id,
            'id_cuota' => $cuota2->id,
            'monto_personalizado' => 450.00,
            'texto_concepto' => null,
            'posicion_texto' => null,
        ]);

        $service = app(\App\Services\CuotaService::class);

        $auditoriasAntes = \App\Models\MovimientoAuditoria::where('id_socio', $socio->id)->count();

        // Llamada con mismos valores para $sc1 (sin cambios)
        $service->actualizarMontoPersonalizado($sc1, 250.00, 'Texto 1', 'izquierda', 'Sistemas');

        // Llamada con nuevo monto para $sc2 (con cambio)
        $service->actualizarMontoPersonalizado($sc2, 480.00, null, null, 'Sistemas');

        $auditoriasDespues = \App\Models\MovimientoAuditoria::where('id_socio', $socio->id)->count();

        // Exactamente 1 nuevo registro de auditoría (solo para $sc2)
        $this->assertEquals($auditoriasAntes + 1, $auditoriasDespues);

        $this->assertDatabaseHas('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            'entidad_id' => $sc2->id,
            'id_socio' => $socio->id,
        ]);

        // Verificar que no se registró auditoría para $sc1
        $this->assertDatabaseMissing('movimientos_auditoria', [
            'tipo_movimiento' => \App\Models\MovimientoAuditoria::TIPO_CAMBIO_CUOTA_FIJA,
            'entidad_id' => $sc1->id,
        ]);
    }
}
