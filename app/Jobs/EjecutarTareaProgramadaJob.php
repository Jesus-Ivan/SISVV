<?php

namespace App\Jobs;

use App\Models\TareaProgramada;
use App\Services\TareaProgramadaService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

class EjecutarTareaProgramadaJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Número máximo de intentos antes de marcar el trabajo como fallido.
     */
    public int $tries = 3;

    /**
     * Segundos de espera entre reintentos.
     */
    public int $backoff = 10;

    /**
     * Tiempo límite de ejecución en segundos.
     */
    public int $timeout = 120;

    /**
     * Eliminar el job si el modelo ya no existe en la base de datos.
     */
    public bool $deleteWhenMissingModels = true;

    /**
     * Create a new job instance.
     */
    public function __construct(public TareaProgramada $tarea)
    {
        // Asignar cola por defecto
        $this->onQueue('default');
    }

    /**
     * Execute the job.
     */
    public function handle(TareaProgramadaService $service): void
    {
        // Recargar el modelo fresco para validar estado actual
        $tarea = $this->tarea->fresh();

        if (!$tarea) {
            Log::channel('sistemas')->warning("EjecutarTareaProgramadaJob: Tarea #{$this->tarea->id} no encontrada en la base de datos.");
            return;
        }

        // Idempotencia: Si ya fue ejecutada o cancelada, no re-procesar
        if ($tarea->esEjecutada()) {
            Log::channel('sistemas')->info("EjecutarTareaProgramadaJob: Tarea #{$tarea->id} ya se encuentra EJECUTADA. Omitiendo.");
            return;
        }

        if ($tarea->esCancelada()) {
            Log::channel('sistemas')->info("EjecutarTareaProgramadaJob: Tarea #{$tarea->id} se encuentra CANCELADA. Omitiendo.");
            return;
        }

        try {
            // Ejecución de la tarea mediante el servicio unificado
            $service->ejecutarTarea($tarea);
        } catch (Throwable $e) {
            Log::channel('sistemas')->error("EjecutarTareaProgramadaJob: Error al ejecutar tarea #{$tarea->id}: {$e->getMessage()}", [
                'tarea_id'   => $tarea->id,
                'tipo_tarea' => $tarea->tipo_tarea,
                'exception'  => $e,
            ]);

            // Si los reintentos se agotaron o falla de forma no reintentable
            if ($this->attempts() >= $this->tries) {
                $tarea->marcarFallida($e);
            }

            throw $e;
        }
    }

    /**
     * Handle a job failure.
     */
    public function failed(?Throwable $exception): void
    {
        try {
            $tarea = $this->tarea->fresh();
            if ($tarea && !$tarea->esEjecutada()) {
                $tarea->marcarFallida(
                    $exception ?? new \RuntimeException('El trabajo de la cola agotó sus reintentos y falló.')
                );
            }
        } catch (Throwable $fallbackError) {
            Log::channel('sistemas')->critical("EjecutarTareaProgramadaJob::failed: No se pudo actualizar estado a FALLIDA para tarea #{$this->tarea->id}: {$fallbackError->getMessage()}");
        }
    }
}
