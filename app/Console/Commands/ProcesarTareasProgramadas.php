<?php

namespace App\Console\Commands;

use App\Services\TareaProgramadaService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Comando de consola para procesar tareas programadas pendientes fuera de ciclo.
 *
 * Signature: tareas:procesar
 * Frecuencia: Cada minuto vía app/Console/Kernel.php
 */
class ProcesarTareasProgramadas extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'tareas:procesar';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Procesa las tareas programadas pendientes fuera del ciclo de facturación mensual';

    /**
     * Execute the console command.
     *
     * @param TareaProgramadaService|null $tareaService
     * @return int
     */
    public function handle(?TareaProgramadaService $tareaService = null): int
    {
        $tareaService = $tareaService ?? app(TareaProgramadaService::class);
        $inicio = microtime(true);
        $timestamp = now()->toIso8601String();

        $this->info("[{$timestamp}] Iniciando procesamiento de tareas programadas fuera de ciclo...");
        Log::channel('sistemas')->info('tareas:procesar: Iniciando ejecución de tareas programadas fuera de ciclo.');

        try {
            $totalProcesadas = $tareaService->procesarTareasPendientesFueraDeCiclo();
            $duracion = round(microtime(true) - $inicio, 2);

            $this->info("Procesamiento completado con éxito. Total de tareas procesadas: {$totalProcesadas} ({$duracion}s).");
            Log::channel('sistemas')->info("tareas:procesar: Ejecución completada exitosamente. Tareas procesadas: {$totalProcesadas} en {$duracion}s.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $duracion = round(microtime(true) - $inicio, 2);

            $this->error("Error crítico durante tareas:procesar ({$duracion}s): " . $e->getMessage());
            Log::channel('sistemas')->error("tareas:procesar: Falló la ejecución de tareas programadas: " . $e->getMessage(), [
                'exception' => $e,
                'trace' => $e->getTraceAsString(),
            ]);

            return self::FAILURE;
        }
    }
}
