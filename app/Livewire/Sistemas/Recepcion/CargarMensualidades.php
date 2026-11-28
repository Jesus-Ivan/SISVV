<?php

namespace App\Livewire\Sistemas\Recepcion;

use App\Jobs\ProcesarFacturacionMensualJob;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

class CargarMensualidades extends Component
{
    #[Validate('required|date')]
    public string $fecha = '';

    public bool $procesando = false;
    public float $porcentaje = 0.0;
    public int $procesados = 0;
    public int $total = 0;
    public int $cargosGenerados = 0;
    public array $errores = [];
    public ?string $mensaje = null;
    public ?string $estado = null; // 'iniciando' | 'procesando' | 'completado' | 'error'

    public function mount(): void
    {
        $this->fecha = now()->toDateString();
        $this->sincronizarDesdeCache();
    }

    /**
     * Sincroniza el estado del componente con el caché de Redis.
     */
    public function sincronizarDesdeCache(): void
    {
        $cached = Cache::get(ProcesarFacturacionMensualJob::CACHE_KEY);
        if ($cached && is_array($cached)) {
            $this->aplicarDatos($cached);
        }
    }

    /**
     * Inicia la facturación mensual despachando el Job a la cola 'sistemas'.
     */
    public function iniciarFacturacion(): void
    {
        $this->validate();

        // Evitar doble clic si ya hay un proceso activo
        if ($this->procesando) {
            return;
        }

        $this->procesando = true;
        $this->porcentaje = 0.0;
        $this->procesados = 0;
        $this->total = 0;
        $this->cargosGenerados = 0;
        $this->errores = [];
        $this->estado = 'iniciando';
        $this->mensaje = 'Despachando tarea a la cola sistemas...';

        // Despachar Job al supervisor dedicado
        ProcesarFacturacionMensualJob::dispatch($this->fecha, auth()->id());
    }

    /**
     * Listener para eventos de WebSocket transmitidos por Echo.
     */
    #[On('echo:facturacion-mensual,.progreso-facturacion')]
    #[On('echo:facturacion-mensual,FacturacionProgresoEvent')]
    public function onProgresoRecibido(array $data): void
    {
        $this->aplicarDatos($data);
    }

    /**
     * Fallback de polling para entornos donde WebSockets experimenten desconexión temporal.
     */
    public function consultarEstado(): void
    {
        if ($this->procesando) {
            $this->sincronizarDesdeCache();
        }
    }

    /**
     * Aplica el arreglo de datos al estado del componente.
     */
    protected function aplicarDatos(array $data): void
    {
        $this->porcentaje = (float) ($data['porcentaje'] ?? 0.0);
        $this->procesados = (int) ($data['procesados'] ?? 0);
        $this->total = (int) ($data['total'] ?? 0);
        $this->cargosGenerados = (int) ($data['cargosGenerados'] ?? 0);
        $this->errores = (array) ($data['errores'] ?? []);
        $this->estado = $data['estado'] ?? null;
        $this->mensaje = $data['mensaje'] ?? null;

        if (in_array($this->estado, ['completado', 'error'])) {
            $this->procesando = false;
        } elseif (in_array($this->estado, ['iniciando', 'procesando'])) {
            $this->procesando = true;
        }
    }

    /**
     * Restablece el componente para una nueva ejecución.
     */
    public function reiniciar(): void
    {
        $this->procesando = false;
        $this->porcentaje = 0.0;
        $this->procesados = 0;
        $this->total = 0;
        $this->cargosGenerados = 0;
        $this->errores = [];
        $this->mensaje = null;
        $this->estado = null;
        Cache::forget(ProcesarFacturacionMensualJob::CACHE_KEY);
    }

    public function render()
    {
        return view('livewire.sistemas.recepcion.cargar-mensualidades');
    }
}
