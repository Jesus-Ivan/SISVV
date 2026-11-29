<?php

namespace App\Exports;

use App\Models\Cuota;
use App\Models\PuntoVenta;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Models\TipoPago;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Concerns\FromArray;

class RecibosExport implements FromArray
{
    protected $recibos;
    protected $cuotas;
    protected $metodos_pago;
    protected $puntos_venta;

    public function __construct(array $recibos)
    {
        $this->recibos = $recibos;
        $this->cuotas = Cuota::all();
        $this->metodos_pago = TipoPago::all();
        $this->puntos_venta = PuntoVenta::all();
    }

    public function array(): array
    {
        $listaPuntos = $this->obtenerListaPuntosVenta();

        // Definimos los títulos de los encabezados base de la tabla
        $encabezados = [
            'FOLIO' => 'FOLIO',
            'FECHA' => 'FECHA',
            'HORA' => 'HORA',
            'NO.SOCIO' => 'NO.SOCIO',
            'NOMBRE' => 'NOMBRE',
            'FORMA PAGO' => 'FORMA PAGO',
            'TOTAL' => 'TOTAL',
            'CUOTA MEMBRESIA MENSUAL' => 'CUOTA MEMBRESIA MENSUAL',
            'MEMBRESIA ANUAL' => 'MEMBRESIA ANUAL',
            'LOCKER MENSUAL' => 'LOCKER MENSUAL',
            'LOCKER ANUAL' => 'LOCKER ANUAL',
            'CARRITO MENSUAL' => 'CARRITO MENSUAL',
            'CARRITO ANUAL' => 'CARRITO ANUAL',
            'CONSUMO MINIMO MENSUAL' => 'CONSUMO MINIMO MENSUAL',
            'RECARGOS 3%' => 'RECARGOS 3%',
        ];

        // Añadimos dinámicamente las columnas de los puntos de venta
        foreach ($listaPuntos as $pvInfo) {
            $encabezados[$pvInfo['nombre_columna']] = $pvInfo['nombre_columna'];
        }

        $encabezadosResto = [
            'EVENTOS' => 'EVENTOS',
            'ESTETICA' => 'ESTETICA',
            'PROPINAS' => 'PROPINAS',
            'SALDO A FAVOR' => 'SALDO A FAVOR',
            'FEDERACION' => 'FEDERACION',
            'ADEUDOS' => 'ADEUDOS',
            'CURSOS' => 'CURSOS',
            'TORNEOS' => 'TORNEOS',
            'NO IDENTIFICADO' => 'NO IDENTIFICADO',
            'TIPO CUOTA' => 'TIPO CUOTA',
            'OBSERVACIONES' => 'OBSERVACIONES',
        ];

        $encabezados = array_merge($encabezados, $encabezadosResto);

        // Filtramos de todas las cuotas, aquellas que son cuotas para alguna membresia (mensual o inactiva o extraordinaria)
        $cuotas_mensualidades = array_filter($this->cuotas->toArray(), function ($cuota) {
            return $cuota['tipo'] == 'INA' || $cuota['tipo'] == 'MEN' || $cuota['tipo'] == 'EXT';
        });
        // Filtramos de todas las cuotas, aquellas que son cuotas para alguna membresia (anual)
        $cuotas_membresia_anual = array_filter($this->cuotas->toArray(), function ($cuota) {
            return $cuota['tipo'] == 'ANU';
        });
        // Filtramos de todas las cuotas, aquellas que son cuotas de un curso
        $cuotas_cursos = array_filter($this->cuotas->toArray(), function ($cuota) {
            return preg_match("/CUR/i", $cuota['tipo']);
        });
        // Filtramos las cuotas, que pertenecen a torneos
        $cuotas_torneos = array_filter($this->cuotas->toArray(), function ($cuota) {
            return $cuota['tipo'] == 'TOR';
        });
        // Filtramos la cuotas, que pertenecen a federacion
        $cuotas_federacion = array_filter($this->cuotas->toArray(), function ($cuota) {
            return preg_match("/FED/i", $cuota['tipo']);
        });

        // array auxiliar
        $data = [];

        // Agregamos los encabezados al array
        $data[] = $encabezados;

        // para cada recibo
        foreach ($this->recibos as $key => $recibo) {
            // corregimos la fecha del array, segun la hora correcta.
            $fecha_aux = $this->convertHours($recibo['created_at']);

            // Buscamos los detalles del recibo
            $detalles_recibo = $this->detallesRecibo($recibo['folio']);

            foreach ($this->metodos_pago as $metodo) {
                $detalles_filtrados = array_filter($detalles_recibo->toArray(), function ($detalle) use ($metodo) {
                    return $detalle->id_tipo_pago == $metodo->id;
                });
                // Si no hubo detalles del recibo, con el metodo de pago en la iteracion actual, omitir
                if (!count($detalles_filtrados))
                    continue;

                // Construimos la fila base del recibo
                $fila = [
                    'FOLIO' => $recibo['folio'],
                    'FECHA' => substr($fecha_aux, 0, 10),
                    'HORA' => substr($fecha_aux, 11, 8),
                    'NO.SOCIO' => $recibo['id_socio'],
                    'NOMBRE' => $recibo['nombre'],
                    'FORMA PAGO' => $metodo->descripcion,
                    'TOTAL' => $recibo['total'],
                    'CUOTA MEMBRESIA MENSUAL' => $this->totalCuotas($cuotas_mensualidades, $detalles_filtrados),
                    'MEMBRESIA ANUAL' => $this->totalCuotas($cuotas_membresia_anual, $detalles_filtrados),
                    'LOCKER MENSUAL' => $this->totalCuota(1, $detalles_filtrados),    // el id de cuota del locker es: 1
                    'LOCKER ANUAL' => $this->totalCuota(40, $detalles_filtrados),    // el id de cuota del locker es: 40
                    'CARRITO MENSUAL' => $this->totalCuota(15, $detalles_filtrados),  // el id del resguardo de carrito es: 15
                    'CARRITO ANUAL' => $this->totalCuota(41, $detalles_filtrados),  // el id del resguardo de carrito es: 41
                    'CONSUMO MINIMO MENSUAL' => $this->totalCuota(2, $detalles_filtrados), // 2 : diferencia de consumo 
                    'RECARGOS 3%' => $this->totalCuota(16, $detalles_filtrados),      // 16: recargo 3%
                ];

                // Desglose dinámico de notas firmadas para cada punto de venta
                foreach ($listaPuntos as $pvInfo) {
                    $fila[$pvInfo['nombre_columna']] = $this->totalPuntoVenta($detalles_filtrados, $pvInfo);
                }

                $filaResto = [
                    'EVENTOS' => $this->totalCuota(20, $detalles_filtrados), // el id de Cuota del: eventos, es: 20
                    'ESTETICA' => $this->totalCuota(19, $detalles_filtrados), // el id de Cuota del: estetica, es: 19
                    'PROPINAS' => $this->totalConcepto($detalles_filtrados, "propina"),
                    'SALDO A FAVOR' => $this->totalSaldoFavor($detalles_filtrados),
                    'FEDERACION' => $this->totalCuotas($cuotas_federacion, $detalles_filtrados),
                    'ADEUDOS' => $this->totalCuota(42, $detalles_filtrados), // el id de Cuota del: adeudo, es: 42
                    'CURSOS' => $this->totalCuotas($cuotas_cursos, $detalles_filtrados),
                    'TORNEOS' => $this->totalCuotas($cuotas_torneos, $detalles_filtrados),
                    'NO IDENTIFICADO' => $this->totalCuota(54, $detalles_filtrados),    // el id de Cuota del: movimiento no identificado, es: 54
                    'TIPO CUOTA' => $this->tipoCuota($recibo['id_socio'], $recibo['folio']),
                    'OBSERVACIONES' => $recibo['observaciones'],
                ];

                $data[] = array_merge($fila, $filaResto);
            }
        }

        return $data;
    }

    /**
     * Prepara el listado de puntos de venta a proyectar en columnas:
     * 1. Preserva el orden y nombres canónicos de los 7 puntos tradicionales.
     * 2. Incorpora dinámicamente los puntos nuevos con su nombre oficial en mayúsculas.
     */
    private function obtenerListaPuntosVenta(): array
    {
        $tradicionales = [
            'BAR' => ['clave' => 'BAR', 'nombre_columna' => 'BAR'],
            'CAD' => ['clave' => 'CAD', 'nombre_columna' => 'CADDIE'],
            'CAF' => ['clave' => 'CAF', 'nombre_columna' => 'CAFETERIA'],
            'LOC' => ['clave' => 'LOC', 'nombre_columna' => 'LOCKERS'],
            'REC' => ['clave' => 'REC', 'nombre_columna' => 'RECEPCION'],
            'RES' => ['clave' => 'RES', 'nombre_columna' => 'RESTAURANT'],
            'BUGABAR' => ['clave' => 'BUGABAR', 'nombre_columna' => 'BUGABAR'],
        ];

        $puntosBd = [];
        foreach ($this->puntos_venta as $pv) {
            $puntosBd[strtoupper(trim($pv->clave))] = $pv;
        }

        $listaPuntos = [];

        // 1. Añadimos primero los tradicionales en el orden canónico
        foreach ($tradicionales as $claveTrad => $info) {
            $pvModel = $puntosBd[$claveTrad] ?? null;
            $listaPuntos[] = [
                'clave' => $claveTrad,
                'nombre' => $pvModel ? $pvModel->nombre : $info['nombre_columna'],
                'nombre_columna' => $info['nombre_columna'],
            ];
            unset($puntosBd[$claveTrad]);
        }

        // 2. Añadimos los puntos adicionales (nuevos) con su nombre oficial en mayúsculas
        $adicionales = [];
        foreach ($puntosBd as $clave => $pv) {
            $nombreOficialMayusc = strtoupper(trim($pv->nombre));
            $adicionales[] = [
                'clave' => $clave,
                'nombre' => $pv->nombre,
                'nombre_columna' => $nombreOficialMayusc ?: $clave,
            ];
        }

        usort($adicionales, fn($a, $b) => strcmp($a['nombre_columna'], $b['nombre_columna']));

        return array_merge($listaPuntos, $adicionales);
    }

    /** 
     * Se encarga de convertir la hora UTC, que viene en String,
     * a una fecha con la hora de la zona America_Mexico en String.
     */
    private function convertHours(string $date)
    {
        $fecha_aux = Carbon::parse($date)->subHours(6);
        return $fecha_aux->toISOString();
    }

    /** 
     * Obtiene los detalles del recibo, unido al estado de cuenta,
     * detalles de pago y venta para recuperar la clave_punto_venta.
     */
    private function detallesRecibo($folio)
    {
        return DB::table('detalles_recibo')
            ->join('estados_cuenta', 'detalles_recibo.id_estado_cuenta', '=', 'estados_cuenta.id')
            ->leftJoin('detalles_ventas_pagos', 'estados_cuenta.id_venta_pago', '=', 'detalles_ventas_pagos.id')
            ->leftJoin('ventas', 'detalles_ventas_pagos.folio_venta', '=', 'ventas.folio')
            ->where('detalles_recibo.folio_recibo', '=', $folio)
            ->select(
                'estados_cuenta.id',
                'estados_cuenta.id_venta_pago',
                'estados_cuenta.folio_evento',
                'estados_cuenta.id_cuota',
                'estados_cuenta.id_socio',
                'estados_cuenta.concepto',
                'estados_cuenta.consumo',
                'ventas.clave_punto_venta',
                'detalles_recibo.*'
            )
            ->get();
    }

    /**
     * Obtenemos todas las membresías del socio desde socios_cuotas.
     * Fallback a socios_membresias si no hay entradas (ej. socios INT).
     */
    private function tipoCuota($id_socio, $folio_recibo)
    {
        $claves = SocioCuota::with('cuota')
            ->where('id_socio', $id_socio)
            ->get()
            ->filter(fn($sc) => !empty($sc->cuota->clave_membresia) && $sc->cuota->clave_membresia !== 'N/A')
            ->pluck('cuota.clave_membresia')
            ->unique()
            ->values();

        if ($claves->isEmpty()) {
            $sm = SocioMembresia::where('id_socio', $id_socio)
                ->orderByRaw("FIELD(estado, 'CAN') ASC")
                ->orderBy('id')
                ->first();
            return $sm?->clave_membresia ?? 'N/R';
        }

        return $claves->implode(', ');
    }

    /**
     * Calcula la suma de los conceptos del recibo si algun concepto coincide con algun id del grupo de cuotas
     */
    private function totalCuotas($cuotas, $detalles_recibo)
    {
        // Variable para acumular el total
        $total = 0;

        foreach ($detalles_recibo as $detalle) {
            // Del concepto del recibo, buscamos si esta en la lista de cuotas
            $cuotas_result = array_filter($cuotas, function ($cuota) use ($detalle) {
                return $detalle->id_cuota == $cuota['id'];
            });
            // Si coincidio con una cuota
            if (count($cuotas_result)) {
                $total += $detalle->monto_pago; // Acumular el monto del pago
            }
        }
        return $total;
    }

    /**
     * Obtiene la suma de una cuota individual, dado los detalles del recibo
     */
    private function totalCuota($id_cuota, $detalles_recibo)
    {
        // Filtramos todas las cuotas (que coincidan con el id) que se pagaron en el recibo
        $cuotas_recibo = array_filter($detalles_recibo, function ($detalle) use ($id_cuota) {
            return $detalle->id_cuota == $id_cuota;
        });
        return array_sum(array_column($cuotas_recibo, 'monto_pago'));
    }

    /**
     * Obtiene el monto total de los detalles del recibo, correspondiente a una venta y un patron 
     * de expresion regular presente al concepto.
     */
    private function totalConcepto($detalles_recibo, $exp_reg)
    {
        // Creamos patron de expresion regular
        $patron = "/$exp_reg/i";
        // Filtramos todos los detalles que coincidan con el patron
        $notas_venta = array_filter($detalles_recibo, function ($detalle) use ($patron) {
            return is_null($detalle->id_cuota) && preg_match($patron, $detalle->concepto);
        });
        return array_sum(array_column($notas_venta, 'monto_pago'));
    }

    /**
     * Obtiene el monto total pagado para un punto de venta determinado
     * a partir de los detalles del recibo.
     */
    private function totalPuntoVenta($detalles_recibo, array $pvInfo)
    {
        $clave = strtoupper(trim($pvInfo['clave']));
        $nombre = strtoupper(trim($pvInfo['nombre'] ?? ''));

        $notas_venta = array_filter($detalles_recibo, function ($detalle) use ($clave, $nombre) {
            // Excluir si tiene cuota asociada
            if (!is_null($detalle->id_cuota)) {
                return false;
            }

            // Excluir propinas (tienen su propia columna 'PROPINAS')
            if (preg_match("/propina/i", $detalle->concepto)) {
                return false;
            }

            // 1. Coincidencia primaria por clave_punto_venta de la venta asociada
            if (!empty($detalle->clave_punto_venta)) {
                if (strcasecmp($detalle->clave_punto_venta, $clave) === 0) {
                    return true;
                }
            }

            // 2. Coincidencia secundaria / fallback histórico por concepto en estados_cuenta
            return match ($clave) {
                'BAR' => (bool) preg_match("/^(?!PROPINA)(.*)(BAR LOUNGE|\d+ - BAR|\bBAR\b)$/i", $detalle->concepto),
                'CAD' => (bool) preg_match("/^(?!PROPINA)(.*)(CADDIE|CADDIE BAR)$/i", $detalle->concepto),
                'CAF' => (bool) preg_match("/^(?!PROPINA)(.*)(CAFETERIA|CAFETERÍA)$/iu", $detalle->concepto),
                'LOC' => (bool) preg_match("/^(?!PROPINA)(.*)(LOCKERS|LOCKER CABALLEROS|LOCKER DAMAS)$/i", $detalle->concepto),
                'REC' => (bool) preg_match("/^(?!PROPINA)(.*)(RECEPCION|RECEPCIÓN)$/iu", $detalle->concepto),
                'RES' => (bool) preg_match("/^(?!PROPINA)(.*)(RESTAURANT|RESTAURANT\/BARRA|BARRA\/RESTAURANT)$/i", $detalle->concepto),
                'BUGABAR' => (bool) preg_match("/^(?!PROPINA)(.*)(BUGABAR)$/i", $detalle->concepto),
                default => (bool) (
                    ($nombre !== '' && preg_match("/^(?!PROPINA)(.*)(" . preg_quote($nombre, '/') . ")$/iu", $detalle->concepto)) ||
                    ($clave !== '' && preg_match("/^(?!PROPINA)(.*)(" . preg_quote($clave, '/') . ")$/iu", $detalle->concepto))
                ),
            };
        });

        return array_sum(array_column($notas_venta, 'monto_pago'));
    }

    private function totalSaldoFavor($detalles_recibo)
    {
        $total = array_sum(array_column($detalles_recibo, 'saldo_favor_generado'));
        if ($total)
            return  $total;
    }
}
