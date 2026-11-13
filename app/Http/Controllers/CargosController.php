<?php

namespace App\Http\Controllers;

use App\Models\Anualidad;
use App\Models\Cuota;
use App\Models\DetalleAnualidad;
use App\Models\EstadoCuenta;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Services\TareaProgramadaService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class CargosController extends Controller
{
    public function __construct(
        protected ?TareaProgramadaService $tareaProgramadaService = null
    ) {
        $this->tareaProgramadaService = $tareaProgramadaService ?? (class_exists(TareaProgramadaService::class) ? app(TareaProgramadaService::class) : null);
    }

    public function cargarMensualidades(Request $request, ?TareaProgramadaService $tareaProgramadaService = null)
    {
        // Parseamos la fecha a una instancia de carbon
        $fechaRaw = $request->input('fecha');
        $fecha = $fechaRaw ? Carbon::parse($fechaRaw) : now();
        $periodo = $fecha->format('Y-m');

        // 1. Hook sincrónico pre-facturación: ejecutar tareas programadas de ciclo
        // antes de obtener la lista de socios activos y generar cargos en estado_cuenta.
        $tareaService = $tareaProgramadaService ?? $this->tareaProgramadaService;
        if (!$tareaService && class_exists(TareaProgramadaService::class)) {
            $tareaService = app(TareaProgramadaService::class);
        }

        if ($tareaService) {
            try {
                Log::info("cargarMensualidades: Ejecutando hook pre-facturación para periodo {$periodo} (Fecha: {$fecha->toDateString()}).");
                $tareasEjecutadas = $tareaService->ejecutarTareasPreFacturacion($periodo, $fecha->copy()->endOfDay());
                Log::info("cargarMensualidades: Hook pre-facturación completado exitosamente. Tareas ejecutadas: {$tareasEjecutadas}.");
            } catch (\Throwable $e) {
                Log::error("cargarMensualidades: Error crítico al ejecutar tareas pre-facturación para periodo {$periodo}: " . $e->getMessage(), [
                    'exception' => $e,
                ]);
                return "Error crítico al ejecutar tareas pre-facturación: " . $e->getMessage() . ". El proceso de facturación mensual no se ejecutó para evitar cobros inconsistentes.";
            }
        }

        // Creamos fecha del mes inmediato anterior (usado para desactivar anualidades)
        $fecha_previa = Carbon::parse($fecha->toDateString())->subMonth();
        // IDs únicos de socios activos (DISTINCT evita procesar el mismo socio N veces con múltiples membresías)
        $socios_ids = SocioMembresia::whereNot('estado', 'CAN')
            ->whereNotIn('clave_membresia', ['EVE', 'INT'])
            ->whereHas('socio')
            ->distinct()
            ->pluck('id_socio');

        //Procesamos cada socio en su propia transaccion, para que un error en uno
        //no revierta el cobro ya aplicado a los demas socios
        $errores = [];
        foreach ($socios_ids as $id_socio) {
            try {
                DB::transaction(function () use ($fecha, $fecha_previa, $id_socio) {
                    //Desactivamos anualidad si tenia una activa previamente
                    $anualidad_fin = $this->desactivarAnualidad($fecha_previa, $id_socio);
                    //Activamos anualidad si esta disponible
                    $anualidad_inicio = $this->activarAnualidad($fecha, $id_socio);
                    //Verificar cargos fijos
                    $this->verificarCargosFijos($id_socio, $anualidad_inicio, $anualidad_fin);

                    //Registros ya cobrados este mes para este socio
                    $estado_cuenta = EstadoCuenta::where('id_socio', $id_socio)
                        ->whereYear('fecha', $fecha->year)
                        ->whereMonth('fecha', $fecha->month)
                        ->whereNotNull('id_cuota')
                        ->get()
                        ->toArray();

                    //Todas las cuotas fijas del socio, agrupadas por id_cuota para detectar multiples. Y agrupada por monto_personalizado.
                    //Esto crea un array: [ 'id_cuota' => ['monto_personalizado' => [...] ... ] ]
                    $socio_cuotas = SocioCuota::with('cuota')
                        ->where('id_socio', $id_socio)
                        ->get()
                        ->groupBy(['id_cuota', 'monto_personalizado']);

                    //Agrupar los cargos del estado de cuenta por id_cuota y cargo.
                    $estadoGrouped = collect($estado_cuenta)->groupBy(['id_cuota', 'cargo']);

                    foreach ($socio_cuotas as $idCuota => $cuotas) {
                        //Obtener de los cargos en el estado de cuenta, la sub-colleccion agrupada por id_cuota
                        $enEstadoAux = $estadoGrouped->get($idCuota, collect());

                        foreach ($cuotas as $monto_personalizado => $rows) {
                            //Obtener de la colleccion agrupada por id_cuota, la sub-colleccion agrupada por cargo. Que coincida con el monto personalizado. o el default
                            $enEstado = $enEstadoAux->get($monto_personalizado ?: $rows[0]->cuota->monto, collect())
                                ->count();

                            // Saltar las primeras $enEstado filas (ya cobradas) e iterar las restantes
                            // Cada fila usa su propio monto_a_cobrar para respetar monto_personalizado distinto
                            foreach ($rows->values()->slice($enEstado) as $sc) {
                                //Descripción base + texto personalizado (si la cuota lo tiene), igual que la carga manual
                                $descripcionBase = $sc->cuota->descripcion . ' ' . $this->getMes($fecha->month) . '-' . $fecha->year;
                                EstadoCuenta::create([
                                    'id_cuota' => $sc->id_cuota,
                                    'id_socio'  => $id_socio,
                                    'concepto'  => $sc->aplicarTextoConcepto($descripcionBase),
                                    'fecha'     => $fecha->toDateString(),
                                    'cargo'     => $sc->monto_a_cobrar,
                                    'abono'     => 0,
                                    'saldo'     => $sc->monto_a_cobrar,
                                ]);
                            }
                        }
                    }
                }, 2);
            } catch (\Throwable $e) {
                Log::error("cargarMensualidades: error procesando socio {$id_socio}: " . $e->getMessage());
                $errores[] = "Socio {$id_socio}: " . $e->getMessage();
            }
        }

        if (!empty($errores)) {
            return "Proceso completado con " . count($errores) . " error(es), revisar storage/logs:\n" . implode("\n", $errores);
        }
        return  'todo bien, vuelve atras ;D';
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

    //Esta funcion se encarga de revisar si la fecha dada como parametro, entra en la anualidad y activarla
    private function activarAnualidad(Carbon $fecha_mensualidad, $idSocio)
    {
        //Ajustamos el dia en 1
        $fecha_mensualidad->day(1);
        //Buscamos si existe anualidad para el socio, dada la fecha de la mensualidad
        $anualidad = Anualidad::where('id_socio', $idSocio)
            ->whereYear('fecha_inicio', $fecha_mensualidad->year)
            ->whereMonth('fecha_inicio', $fecha_mensualidad->month)
            ->first();
        //Si existe la anualidad, aplicamos su activación (estado ANU + borrado/cancelación marcados)
        if ($anualidad) {
            $anualidad->activar();
        }
        return $anualidad;
    }

    private function desactivarAnualidad(Carbon $fecha_previa, $idSocio)
    {
        //Creamos una fecha de carbon, correspondiente al mes inmediato anterior, dado el parametro fecha
        $fecha_previa->day(1);
        //Buscamos una anualidad cuya fecha_fin corresponda al mes anterior.
        $anualidad = Anualidad::where('id_socio', $idSocio)
            ->whereYear('fecha_fin', $fecha_previa->year)
            ->whereMonth('fecha_fin', $fecha_previa->month)
            ->first();
        //Si existe algun registro, cambiar estado de la membresia
        if ($anualidad) {
            //Buscamos la fila exacta por clave_membresia (evita tocar fila arbitraria con múltiples membresías)
            $socio_membresia = SocioMembresia::where('id_socio', $idSocio)
                ->where('clave_membresia', $anualidad->clave_mem_f)
                ->first();
            if (!$socio_membresia)
                throw new Exception("No hay registro en la tabla socios_membresias para el socio: " . $idSocio);
            //Actualizamos el estado de la membresia al estado previo registrado en la anualidad
            $socio_membresia->estado = $anualidad->estado_mem_f;
            $socio_membresia->save();
        }
        return $anualidad;
    }

    private function verificarCargosFijos($id_socio, $anualidad_inicio, $anualidad_fin)
    {
        if ($anualidad_fin && is_null($anualidad_inicio)) {
            // CASO 2: La anualidad terminó y el socio no renovó.
            // Sus lockers (y cuotas de membresía si aplica) se convierten en cuotas mensuales en socios_cuotas.
            $this->crearCargosNuevos($anualidad_fin, $id_socio, true);
        } elseif (is_null($anualidad_fin) && $anualidad_inicio) {
            // CASO 1: Socio sin anualidad previa que inicia una nueva anualidad.
            $this->eliminarCargosAnteriores($id_socio, $anualidad_inicio->clave_mem_f);
            // Salvaguarda: si detalles_anualidades tiene lockers anuales sin asignar (id_locker null),
            // y el socio tiene lockers mensuales activos en socios_cuotas, vincularlos y eliminar la cuota mensual.
            $this->vincularLockersMensualesAAnualidad($id_socio, $anualidad_inicio);
        } elseif ($anualidad_fin && $anualidad_inicio) {
            // CASO 3: El socio renovó su anualidad a tiempo.
            $this->eliminarCargosAnteriores($id_socio, $anualidad_inicio->clave_mem_f);
            $this->procesarRenovacionAnualidad($id_socio, $anualidad_fin, $anualidad_inicio);
        }
    }

    /**
     * Salvaguarda para el Caso 1 (o renovaciones sin id_locker asignado):
     * Si detalles_anualidades contiene cuotas de locker anual con id_locker nulo,
     * busca cuotas de locker mensual del socio en socios_cuotas con id_locker asignado,
     * transfiere el id_locker al detalle anual y elimina la cuota mensual.
     */
    private function vincularLockersMensualesAAnualidad($id_socio, $anualidad_inicio)
    {
        $detallesSinLocker = DetalleAnualidad::where('id_anualidad', $anualidad_inicio->id)
            ->whereNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get();

        if ($detallesSinLocker->isEmpty()) {
            return;
        }

        $cuotasMensualesLocker = SocioCuota::where('id_socio', $id_socio)
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get();

        foreach ($detallesSinLocker as $detalle) {
            $sc = $cuotasMensualesLocker->shift();
            if ($sc) {
                $detalle->id_locker = $sc->id_locker;
                $detalle->save();
                $sc->delete();
            }
        }
    }

    /**
     * Procesa la renovación de anualidad (Caso 3):
     * - Si la nueva anualidad tiene lockers anuales con id_locker nulo, hereda los id_locker
     *   de los detalles de la anualidad previa.
     * - No genera cargos mensuales para los lockers renovados.
     * - Si hubo renovación parcial (quedaron lockers de la anualidad fin no renovados),
     *   convierte únicamente los lockers no renovados a cuotas mensuales.
     */
    private function procesarRenovacionAnualidad($id_socio, $anualidad_fin, $anualidad_inicio)
    {
        $detallesFinLockers = DetalleAnualidad::where('id_anualidad', $anualidad_fin->id)
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get();

        $detallesInicioLockers = DetalleAnualidad::where('id_anualidad', $anualidad_inicio->id)
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get();

        // 1. Heredar id_locker si en la nueva anualidad vinieron con id_locker nulo
        $lockersUsadosEnInicio = $detallesInicioLockers->pluck('id_locker')->filter()->values()->all();
        $disponiblesFin = $detallesFinLockers->filter(function ($df) use ($lockersUsadosEnInicio) {
            return !in_array($df->id_locker, $lockersUsadosEnInicio);
        });

        foreach ($detallesInicioLockers as $di) {
            if (is_null($di->id_locker)) {
                $heredado = $disponiblesFin->shift();
                if ($heredado) {
                    $di->id_locker = $heredado->id_locker;
                    $di->save();
                    $lockersUsadosEnInicio[] = $heredado->id_locker;
                }
            }
        }

        // Si todavía quedan detalles anuales sin locker en inicio, aplicar salvaguarda con socios_cuotas
        $this->vincularLockersMensualesAAnualidad($id_socio, $anualidad_inicio);

        // Recalcular los lockers renovados finales
        $lockersRenovados = DetalleAnualidad::where('id_anualidad', $anualidad_inicio->id)
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->pluck('id_locker')
            ->all();

        // 2. Para la anualidad previa, llamar a crearCargosNuevos pero:
        // - Sin cuotas mensuales de membresía (enable_mensualidad = false)
        // - Omitiendo los lockers que fueron renovados (skipLockerIds = $lockersRenovados)
        // Esto automáticamente convierte a mensual los lockers que NO se hayan renovado.
        $this->crearCargosNuevos($anualidad_fin, $id_socio, false, $lockersRenovados);
    }

    /**
     * Elimina de la tabla 'socios_cuotas', las cuotas previas (auto_delete) que correspondan
     * a la membresia que entra en anualidad, asi como los cargos de LOCKER/RESGUARDO
     * (cuotas sin clave_membresia) generados para esa anualidad. Evita borrar cargos
     * auto_delete de otras membresias del mismo socio (caso de socios con multiples membresias).
     */
    private function eliminarCargosAnteriores($id_socio, $clave_membresia)
    {
        SocioCuota::where([
            ['id_socio', '=', $id_socio],
            ['auto_delete', '=', true]
        ])
            ->whereHas('cuota', function ($q) use ($clave_membresia) {
                $q->where('clave_membresia', $clave_membresia)
                    ->orWhere(function ($q2) {
                        $q2->whereNull('clave_membresia')
                            ->where('tipo', 'like', '%MEN%')
                            ->where(function ($q3) {
                                $q3->where('tipo', 'like', '%LOC%')
                                    ->orWhere('tipo', 'like', '%RES%')
                                    ->orWhere('descripcion', 'like', '%LOCKER%');
                            });
                    });
            })
            ->delete();
    }

    /**
     * Crea los nuevos cargos fijos en la tabla 'socios_cuotas' a partir de los detalles de una anualidad vencida.
     *
     * @param Anualidad $anualidad_fin
     * @param int $id_socio
     * @param bool $enable_mensualidad Habilita crear cuota mensual de membresía
     * @param array $skipLockerIds Lista de id_locker que no deben crearse como mensual (ya renovados)
     */
    private function crearCargosNuevos($anualidad_fin, $id_socio, $enable_mensualidad = true, array $skipLockerIds = [])
    {
        // Buscamos los detalles de la anualidad
        $detalles_anualidad = DetalleAnualidad::where('id_anualidad', $anualidad_fin->id)->get();

        // Para cada detalle, cargar la cuota en la tabla 'socios_cuotas'
        foreach ($detalles_anualidad as $detalle) {
            // Buscamos la cuota original que se itera
            $cuota_org = Cuota::find($detalle->id_cuota);
            if (!$cuota_org) {
                continue;
            }

            $cuota_nueva = null;
            $esLocker = preg_match("/LOC/i", $cuota_org->tipo) || preg_match("/LOCKER/i", $cuota_org->descripcion);

            // Si la cuota tiene clave de membresia
            if ($cuota_org->clave_membresia) {
                // Si no se habilito la carga de las cuotas mensuales (correspondientes a la membresia)
                if (!$enable_mensualidad) {
                    continue;
                }
                $cuota_nueva = Cuota::where([
                    ['clave_membresia', '=', $cuota_org->clave_membresia],
                    ['tipo', '=', 'MEN']
                ])->first();
            } elseif ($esLocker) {
                // Si el locker está en la lista de renovados, no crear cuota mensual
                if ($detalle->id_locker && in_array($detalle->id_locker, $skipLockerIds)) {
                    continue;
                }
                // Idempotencia: si ya existe cuota para este locker y socio en socios_cuotas, omitir
                if ($detalle->id_locker && SocioCuota::where('id_socio', $id_socio)->where('id_locker', $detalle->id_locker)->exists()) {
                    continue;
                }
                // Buscar dinámicamente la cuota mensual de locker
                $cuota_nueva = Cuota::where('descripcion', 'like', '%LOCKER%')
                    ->where('tipo', 'like', '%MEN%')
                    ->first();
                if (!$cuota_nueva) {
                    $cuota_nueva = Cuota::where([
                        ['tipo', 'like', '%LOC%'],
                        ['tipo', 'like', '%MEN%']
                    ])->first();
                }
            } elseif (preg_match("/RES/i", $cuota_org->tipo)) {
                $cuota_nueva = Cuota::where([
                    ['tipo', 'like', '%RES%'],
                    ['tipo', 'like', '%MEN%']
                ])->first();
            }

            if ($cuota_nueva) {
                // Agregamos cuota mensual en la tabla 'socios_cuotas'
                SocioCuota::create([
                    'id_socio'    => $id_socio,
                    'id_cuota'    => $cuota_nueva->id,
                    'id_locker'   => $esLocker ? $detalle->id_locker : null,
                    'auto_delete' => true, // Indicador de eliminacion, para la activacion de la anualidad
                ]);
            }
        }
    }
}
