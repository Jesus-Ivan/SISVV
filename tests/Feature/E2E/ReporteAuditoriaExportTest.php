<?php

namespace Tests\Feature\E2E;

use App\Exports\AuditoriaExport;
use App\Exports\Sheets\Auditoria\CategoriaAuditoriaSheet;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Models\User;
use App\Models\UserPermisos;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class ReporteAuditoriaExportTest extends TestCase
{
    use DatabaseTransactions;

    protected User $usuarioSistemas;

    protected function setUp(): void
    {
        parent::setUp();

        $this->usuarioSistemas = User::factory()->create([
            'name'  => 'Sistemas Reportes Audit',
            'email' => 'sis.audit.rep.' . uniqid() . '@vistaverde.test',
        ]);

        UserPermisos::create([
            'id_user'            => $this->usuarioSistemas->id,
            'clave_departamento' => MovimientoAuditoria::DEPTO_SISTEMAS,
        ]);

        $this->actingAs($this->usuarioSistemas);
    }

    protected function crearSocio(array $overrides = []): Socio
    {
        return Socio::create(array_merge([
            'nombre'         => 'Laura',
            'apellido_p'     => 'Esquivel',
            'apellido_m'     => 'Valdes',
            'fecha_registro' => now()->toDateString(),
            'correo1'        => 'socio.audit.rep.' . uniqid() . '@vistaverde.test',
            'firma'          => 0,
        ], $overrides));
    }

    public function test_categorias_cubren_todos_los_tipos_validos_sin_duplicados(): void
    {
        $categorias = MovimientoAuditoria::categorias();

        $this->assertCount(7, $categorias);

        $tiposAgrupados = [];
        foreach ($categorias as $meta) {
            $this->assertLessThanOrEqual(31, mb_strlen($meta['titulo']));
            $this->assertDoesNotMatchRegularExpression('/[\\\\\/\?\*\[\]\:]/', $meta['titulo']);
            $tiposAgrupados = array_merge($tiposAgrupados, $meta['tipos']);
        }

        $this->assertCount(count(MovimientoAuditoria::TIPOS_VALIDOS), $tiposAgrupados);
        $this->assertCount(count(array_unique($tiposAgrupados)), $tiposAgrupados);
        $this->assertEmpty(array_diff(MovimientoAuditoria::TIPOS_VALIDOS, $tiposAgrupados));
    }

    public function test_export_genera_solo_hojas_de_categorias_con_registros_y_formatea_datos_legibles(): void
    {
        $socio = $this->crearSocio();

        $movMem = MovimientoAuditoria::create([
            'tipo_movimiento'  => MovimientoAuditoria::TIPO_CAMBIO_ESTADO_MEMBRESIA,
            'entidad_tipo'     => 'SocioMembresia',
            'entidad_id'       => '10',
            'id_socio'         => $socio->id,
            'socio_nombre'     => 'Laura Esquivel Valdes',
            'id_usuario'       => $this->usuarioSistemas->id,
            'usuario_nombre'   => $this->usuarioSistemas->name,
            'departamento'     => MovimientoAuditoria::DEPTO_RECEPCION,
            'origen'           => MovimientoAuditoria::ORIGEN_MANUAL,
            'datos_anteriores' => ['clave_membresia' => 'IND', 'estado' => 'MEN'],
            'datos_nuevos'     => ['clave_membresia' => 'IND', 'estado' => 'INA', 'activo' => false],
            'descripcion'      => 'Suspensión temporal',
        ]);

        $movLocker = MovimientoAuditoria::create([
            'tipo_movimiento'  => MovimientoAuditoria::TIPO_ASIGNACION_LOCKER,
            'entidad_tipo'     => 'Locker',
            'entidad_id'       => '25',
            'id_socio'         => $socio->id,
            'socio_nombre'     => 'Laura Esquivel Valdes',
            'id_usuario'       => $this->usuarioSistemas->id,
            'usuario_nombre'   => $this->usuarioSistemas->name,
            'departamento'     => MovimientoAuditoria::DEPTO_LOCKERS,
            'origen'           => MovimientoAuditoria::ORIGEN_PROGRAMADO,
            'datos_anteriores' => ['estado_actual' => 'DISPONIBLE'],
            'datos_nuevos'     => [
                'numero'          => 104,
                'seccion'         => 'DAMAS',
                'nombre_asignado' => 'Laura Esquivel Valdes',
                'excepcional'     => true,
            ],
            'descripcion'      => 'Asignación locker damas',
        ]);

        $export = new AuditoriaExport(collect([$movMem, $movLocker]));
        $sheets = $export->sheets();

        // Solo las 2 categorías con datos (sin hoja Resumen ni hojas vacías)
        $this->assertCount(2, $sheets);
        $this->assertEquals('Socios y Membresias', $sheets[0]->title());
        $this->assertEquals('Lockers', $sheets[1]->title());

        $filasLocker = $sheets[1]->array();
        $this->assertCount(1, $filasLocker);
        $this->assertEquals('Asignación de Locker', $filasLocker[0][3]);
        $this->assertStringContainsString('Numero: 104', $filasLocker[0][13]);
        $this->assertStringContainsString('Excepcional: Sí', $filasLocker[0][13]);
        $this->assertStringNotContainsString('{', $filasLocker[0][13]);
        $this->assertStringNotContainsString('"', $filasLocker[0][13]);

        $textoFormateado = CategoriaAuditoriaSheet::formatearDatos([
            'id_socio' => 12,
            'cuotas'   => [['id' => 1, 'monto' => 500]],
        ]);
        $this->assertStringContainsString('ID Socio: 12', $textoFormateado);
        $this->assertStringContainsString('[1] ID=1, Monto=500', $textoFormateado);
    }

    public function test_endpoint_descarga_excel_y_aplica_filtros_de_categoria_departamento_y_socio(): void
    {
        Excel::fake();

        $socioA = $this->crearSocio(['nombre' => 'SocioA']);
        $socioB = $this->crearSocio(['nombre' => 'SocioB']);

        $fecha = now()->toDateString();

        $movA = MovimientoAuditoria::create([
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ASIGNACION_LOCKER,
            'entidad_tipo'    => 'Locker',
            'entidad_id'      => '88',
            'id_socio'        => $socioA->id,
            'socio_nombre'    => 'SocioA Esquivel Valdes',
            'id_usuario'      => $this->usuarioSistemas->id,
            'usuario_nombre'  => $this->usuarioSistemas->name,
            'departamento'    => MovimientoAuditoria::DEPTO_LOCKERS,
            'origen'          => MovimientoAuditoria::ORIGEN_MANUAL,
            'datos_nuevos'    => ['numero' => 88, 'seccion' => 'CABALLEROS'],
            'descripcion'     => 'Movimiento A',
        ]);

        MovimientoAuditoria::create([
            'tipo_movimiento' => MovimientoAuditoria::TIPO_ALTA_SOCIO,
            'entidad_tipo'    => 'Socio',
            'entidad_id'      => (string) $socioB->id,
            'id_socio'        => $socioB->id,
            'socio_nombre'    => 'SocioB Esquivel Valdes',
            'id_usuario'      => $this->usuarioSistemas->id,
            'usuario_nombre'  => $this->usuarioSistemas->name,
            'departamento'    => MovimientoAuditoria::DEPTO_RECEPCION,
            'origen'          => MovimientoAuditoria::ORIGEN_MANUAL,
            'descripcion'     => 'Movimiento B',
        ]);

        $response = $this->post(route('sistemas.reportes.auditoria'), [
            'fechaInicio'  => $fecha,
            'fechaFin'     => $fecha,
            'filtroTipo'   => 'CAT:lockers',
            'departamento' => MovimientoAuditoria::DEPTO_LOCKERS,
            'idSocio'      => $socioA->id,
        ]);

        $response->assertOk();

        Excel::assertDownloaded("Reporte Auditoria {$fecha} - {$fecha}.xlsx", function (AuditoriaExport $export) use ($movA) {
            $sheets = $export->sheets();
            if (count($sheets) !== 1 || $sheets[0]->title() !== 'Lockers') {
                return false;
            }

            $rows = $sheets[0]->array();
            return count($rows) === 1 && $rows[0][0] === $movA->id;
        });
    }

    public function test_endpoint_redirige_con_aviso_si_no_hay_registros_y_valida_fechas(): void
    {
        Excel::fake();

        // Rango sin registros
        $responseVacio = $this->from(route('sistemas.reportes'))
            ->post(route('sistemas.reportes.auditoria'), [
                'fechaInicio'  => '2018-01-01',
                'fechaFin'     => '2018-01-02',
                'filtroTipo'   => 'TODOS',
                'departamento' => 'TODOS',
            ]);

        $responseVacio->assertRedirect(route('sistemas.reportes'));
        $responseVacio->assertSessionHas('auditoria_warning');

        // Fecha fin menor que fecha inicio
        $responseInvalido = $this->from(route('sistemas.reportes'))
            ->post(route('sistemas.reportes.auditoria'), [
                'fechaInicio' => '2026-11-20',
                'fechaFin'    => '2026-11-10',
            ]);

        $responseInvalido->assertRedirect(route('sistemas.reportes'));
        $responseInvalido->assertSessionHasErrors('fechaFin');
    }

    public function test_vista_reportes_sistemas_renderiza_seccion_auditoria(): void
    {
        $response = $this->get(route('sistemas.reportes'));

        $response->assertOk();
        $response->assertSee('Reporte de Auditoría de Movimientos');
        $response->assertSee(route('sistemas.reportes.auditoria'));
    }
}
