<?php

namespace App\Http\Controllers;

use App\Jobs\ProcesarFacturacionMensualJob;
use App\Models\Cuota;
use App\Models\EstadoCuenta;
use App\Models\SocioMembresia;
use App\Services\FacturacionService;
use App\Services\TareaProgramadaService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CargosController extends Controller
{
    public function __construct(
        protected ?TareaProgramadaService $tareaProgramadaService = null,
        protected ?FacturacionService $facturacionService = null
    ) {
        $this->tareaProgramadaService = $tareaProgramadaService ?? (class_exists(TareaProgramadaService::class) ? app(TareaProgramadaService::class) : null);
        $this->facturacionService = $facturacionService ?? (class_exists(FacturacionService::class) ? app(FacturacionService::class) : null);
    }

    public function cargarMensualidades(Request $request, ?TareaProgramadaService $tareaProgramadaService = null)
    {
        // Parseamos la fecha a una instancia de Carbon
        $fechaRaw = $request->input('fecha');
        $fecha = $fechaRaw ? Carbon::parse($fechaRaw) : now();

        // Si la petición solicita ejecución asíncrona (ej. AJAX o API)
        if ($request->wantsJson() || $request->boolean('async')) {
            ProcesarFacturacionMensualJob::dispatch($fecha->toDateString(), auth()->id());
            return response()->json([
                'status' => 'queued',
                'queue' => 'sistemas',
                'message' => 'Proceso de facturación mensual encolado exitosamente en la cola sistemas.',
                'fecha' => $fecha->toDateString(),
            ]);
        }

        // Ejecución sincrónica directa (CLI, tests unitarios, o llamadas tradicionales)
        $facturacion = $this->facturacionService ?? app(FacturacionService::class);
        if ($tareaProgramadaService) {
            $facturacion = new FacturacionService($tareaProgramadaService);
        }

        try {
            $resultado = $facturacion->facturar($fecha, chunkSize: 50, chunkPauseMicroseconds: 0);
            return $facturacion->formatearRespuestaLegacy($resultado);
        } catch (\Throwable $e) {
            Log::channel('sistemas')->error("cargarMensualidades: " . $e->getMessage(), ['exception' => $e]);
            return $e->getMessage();
        }
    }

    public function calcularRecargos(Request $request)
    {
        //Parseamos la fecha a una instancia de carbon
        $fecha = Carbon::parse($request->input('fecha'));

        $fecha_inicio_mes = Carbon::create($fecha->year, $fecha->month, 1)->toDateString();

        //IDs únicos de socios activos (DISTINCT evita procesar el mismo socio N veces con múltiples membresías)
        $socios_ids = SocioMembresia::whereNot('estado', 'CAN')
            ->whereNot('clave_membresia', 'INT')
            ->whereHas('socio', function ($query) {
                $query->whereNull('deleted_at');
            })
            ->distinct()
            ->pluck('id_socio');

        //Obtenemos el registro correspondiente al recargo de la tabla 'cuotas'
        $recargo_cuota = Cuota::where('descripcion', 'like', '%RECARGO%')->first();

        DB::transaction(function () use ($socios_ids, $fecha_inicio_mes, $fecha, $recargo_cuota) {
            //Para cada socio único
            foreach ($socios_ids as $id_socio) {
                //Obtenemos el estado de cuenta del socio, con los conceptos a deber.
                $estado_cuenta = EstadoCuenta::where('id_socio', $id_socio)
                    ->where('vista', 'ORD')
                    ->where('saldo', '>', '0')
                    ->get();
                //Separamos los conceptos que sean previos al mes al que se aplican los recargos
                $estado_deuda_anterior = $estado_cuenta->where('fecha', '<', $fecha_inicio_mes);
                //Obtenemos los conceptos del estado de cuenta, en el mes que aplican los recargos
                $estado_mes_actual = $estado_cuenta->where('id_socio', '=', $id_socio)
                    ->where('fecha', '>=', $fecha_inicio_mes)
                    ->where('fecha', '<=', $fecha->toDateString())
                    ->where('saldo', '>', '0');

                //Filtar los registros que sean notas y solo deja las cuotas del mes actual
                $estado_sin_notas = array_filter($estado_mes_actual->toArray(), function ($concepto) {
                    return $concepto['id_cuota'] || $concepto['folio_evento'];
                });

                $suma_deuda_anterior = array_sum(array_column($estado_deuda_anterior->toArray(), 'saldo'));
                $suma_deuda_actual = array_sum(array_column($estado_sin_notas, 'saldo'));

                $recargo_calculado = ($suma_deuda_anterior + $suma_deuda_actual) * 0.03;

                if ($recargo_calculado > 0) {
                    EstadoCuenta::create([
                        'id_cuota' => $recargo_cuota->id,
                        'id_socio' => $id_socio,
                        'concepto' => $recargo_cuota->descripcion . ' ' . $this->getMes($fecha->month) . '-' . $fecha->year,
                        'fecha' => $fecha->toDateString(),
                        'cargo' => $recargo_calculado,
                        'abono' => 0,
                        'saldo' => $recargo_calculado,
                    ]);
                }
            }
        }, 2);

        return 'se cargaron los recargos del 3%';
    }

    public function cargarDiferencias(Request $request)
    {
        //Recuperamos la fecha de la peticion post
        $fecha = $request->input('fecha');
        //Creamos una fecha de carbon con el dia 1 del mes anterior.
        $fechaAnterior = Carbon::parse($fecha)->day(1)->subMonth();
        //MAX(consumo_minimo) por socio entre sus membresías MEN/ANU — evita duplicados con múltiples membresías
        $socios = SocioMembresia::whereIn('estado', ['MEN', 'ANU'])
            ->whereHas('socio')
            ->join('membresias', 'socios_membresias.clave_membresia', '=', 'membresias.clave')
            ->select('socios_membresias.id_socio', DB::raw('MAX(membresias.consumo_minimo) as consumo_minimo'))
            ->groupBy('socios_membresias.id_socio')
            ->having('consumo_minimo', '>', 0)
            ->get();
        //Buscamos la cuota correspondiente a la diferencia de consumo (multa)
        $cuota = Cuota::where('tipo', 'MUL')
            ->where('descripcion', 'like', '%CONSUMO%')
            ->first();
        //Si no hay cuota en la BD, error
        if (!$cuota) {
            throw new Exception("No se encontro la cuota de diferencia de consumo", 1);
        }

        //Creamos la transaccion
        DB::transaction(function () use ($socios, $fechaAnterior, $fecha, $cuota) {
            foreach ($socios as $socio) {
                //Idempotencia: si ya existe el cargo de diferencia para este mes, omitir
                $yaExiste = EstadoCuenta::where('id_socio', $socio->id_socio)
                    ->where('id_cuota', $cuota->id)
                    ->whereYear('fecha', Carbon::parse($fecha)->year)
                    ->whereMonth('fecha', Carbon::parse($fecha)->month)
                    ->exists();
                if ($yaExiste) continue;

                //Obtenemos el consumo del mes previo del socio
                $consumo_anterior = EstadoCuenta::where('id_socio', $socio->id_socio)
                    ->where('consumo', 1)
                    ->whereYear('fecha',  $fechaAnterior->year)
                    ->whereMonth('fecha', $fechaAnterior->month)
                    ->get();
                //Calculamos el consumo total del mes anterior
                $consumo = array_sum(array_column($consumo_anterior->toArray(), 'cargo'));
                //Realizamos la diferencia
                $diferencia = $socio->consumo_minimo - $consumo;
                //Si la diferencia es mayor a 0, creamos un nuevo estado de cuenta
                if ($diferencia > 0) {
                    EstadoCuenta::create([
                        'id_cuota' => $cuota->id,
                        'id_socio' => $socio->id_socio,
                        'concepto' => $cuota->descripcion . ' DE: ' . $this->getMes($fechaAnterior->month) . ' ' . $fechaAnterior->year,
                        'fecha' => $fecha,
                        'cargo' => $diferencia,
                        'abono' => 0,
                        'saldo' => $diferencia,
                        'consumo' => 0,
                    ]);
                }
            }
        }, 2);
        return 'Todo ha ido bien con las diferencias de consumo';
    }

    //Recibe un numero de mes y devuelve el mes en español
    private function getMes($fecha)
    {
        switch ($fecha) {
            case 1:
                return 'ENERO';
            case 2:
                return 'FEBRERO';
            case 3:
                return 'MARZO';
            case 4:
                return 'ABRIL';
            case 5:
                return 'MAYO';
            case 6:
                return 'JUNIO';
            case 7:
                return 'JULIO';
            case 8:
                return 'AGO';
            case 9:
                return 'SEPTIEMBRE';
            case 10:
                return 'OCTUBRE';
            case 11:
                return 'NOVIEMBRE';
            case 12:
                return 'DICIEMBRE';
            default:
                return 'error';
        }
    }
}
