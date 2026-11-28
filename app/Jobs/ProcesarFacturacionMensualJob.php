<?php

namespace App\Jobs;

use App\Events\FacturacionProgresoEvent;
use App\Services\FacturacionService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcesarFacturacionMensualJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Margen amplio de tiempo de ejecución (15 minutos).
     */
    public int $timeout = 900;

    /**
     * No reintentar en bucle procesos financieros masivos.
     */
    public int $tries = 1;

    /**
     * Clave en Cache para persistencia de estado accesible por Livewire y Polling.
     */
    public const CACHE_KEY = 'facturacion_mensual_estado';

    /**
     * @param string|null $fechaString Fecha a facturar en formato Y-m-d (null = hoy)
     * @param int|null $idUsuario ID del usuario que disparó el proceso
     */
    public function __construct(
        public ?string $fechaString = null,
        public ?int $idUsuario = null
    ) {
        // Enrutar al supervisor dedicado de sistemas
        $this->onQueue('sistemas');
    }

    /**
     * Ejecuta el trabajo en segundo plano.
     */
    public function handle(FacturacionService $facturacionService): void
    {
        $fecha = $this->fechaString ? Carbon::parse($this->fechaString) : now();
        $fechaFormato = $fecha->toDateString();

        Log::channel('sistemas')->info("ProcesarFacturacionMensualJob: Iniciando ejecución asíncrona para fecha {$fechaFormato} (Usuario ID: {$this->idUsuario}).");

        // Estado inicial
        $estadoInicial = [
            'porcentaje' => 0,
            'procesados' => 0,
            'total' => 0,
            'estado' => 'iniciando',
            'cargosGenerados' => 0,
            'errores' => [],
            'mensaje' => 'Iniciando facturación y verificación de tareas pre-facturación...',
            'fecha' => $fechaFormato,
            'actualizado_en' => now()->toIso8601String(),
        ];
        Cache::put(self::CACHE_KEY, $estadoInicial, now()->addHours(2));
        broadcast(new FacturacionProgresoEvent(
            porcentaje: 0,
            procesados: 0,
            total: 0,
            estado: 'iniciando',
            cargosGenerados: 0,
            errores: [],
            mensaje: 'Iniciando facturación...',
            fecha: $fechaFormato
        ));

        try {
            // Callback invocado al terminar cada chunk de 50 socios
            $onChunkProcessed = function (int $procesados, int $total, int $cargosGenerados, array $errores) use ($fechaFormato) {
                $porcentaje = $total > 0 ? min(99.0, round(($procesados / $total) * 100, 2)) : 100.0;
                $datosProgreso = [
                    'porcentaje' => $porcentaje,
                    'procesados' => $procesados,
                    'total' => $total,
                    'estado' => 'procesando',
                    'cargosGenerados' => $cargosGenerados,
                    'errores' => $errores,
                    'mensaje' => "Procesando bloque: {$procesados} de {$total} socios...",
                    'fecha' => $fechaFormato,
                    'actualizado_en' => now()->toIso8601String(),
                ];

                Cache::put(self::CACHE_KEY, $datosProgreso, now()->addHours(2));

                broadcast(new FacturacionProgresoEvent(
                    porcentaje: $porcentaje,
                    procesados: $procesados,
                    total: $total,
                    estado: 'procesando',
                    cargosGenerados: $cargosGenerados,
                    errores: $errores,
                    mensaje: $datosProgreso['mensaje'],
                    fecha: $fechaFormato
                ));
            };

            // Ejecución con bloques de 50 socios y micro-pausa de 500 ms (500,000 µs)
            $resultado = $facturacionService->facturar(
                fecha: $fecha,
                chunkSize: 50,
                chunkPauseMicroseconds: 500000,
                onChunkProcessed: $onChunkProcessed,
                idUsuarioEjecutor: $this->idUsuario
            );

            // Estado final completado
            $estadoFinal = [
                'porcentaje' => 100.0,
                'procesados' => $resultado['procesados'],
                'total' => $resultado['total_socios'],
                'estado' => 'completado',
                'cargosGenerados' => $resultado['cargos_generados'],
                'errores' => $resultado['errores'],
                'mensaje' => "Facturación mensual finalizada. Se generaron {$resultado['cargos_generados']} cargos.",
                'fecha' => $fechaFormato,
                'actualizado_en' => now()->toIso8601String(),
            ];

            Cache::put(self::CACHE_KEY, $estadoFinal, now()->addHours(2));

            broadcast(new FacturacionProgresoEvent(
                porcentaje: 100.0,
                procesados: $resultado['procesados'],
                total: $resultado['total_socios'],
                estado: 'completado',
                cargosGenerados: $resultado['cargos_generados'],
                errores: $resultado['errores'],
                mensaje: $estadoFinal['mensaje'],
                fecha: $fechaFormato
            ));

            Log::channel('sistemas')->info("ProcesarFacturacionMensualJob: Ejecución completada exitosamente.");
        } catch (Throwable $e) {
            Log::channel('sistemas')->error("ProcesarFacturacionMensualJob: Error fatal durante la facturación: " . $e->getMessage(), [
                'exception' => $e,
            ]);

            $estadoError = [
                'porcentaje' => 0,
                'procesados' => 0,
                'total' => 0,
                'estado' => 'error',
                'cargosGenerados' => 0,
                'errores' => [$e->getMessage()],
                'mensaje' => 'Ocurrió un error crítico durante el proceso: ' . $e->getMessage(),
                'fecha' => $fechaFormato,
                'actualizado_en' => now()->toIso8601String(),
            ];

            Cache::put(self::CACHE_KEY, $estadoError, now()->addHours(2));

            broadcast(new FacturacionProgresoEvent(
                porcentaje: 0,
                procesados: 0,
                total: 0,
                estado: 'error',
                cargosGenerados: 0,
                errores: [$e->getMessage()],
                mensaje: $estadoError['mensaje'],
                fecha: $fechaFormato
            ));

            throw $e;
        }
    }
}
