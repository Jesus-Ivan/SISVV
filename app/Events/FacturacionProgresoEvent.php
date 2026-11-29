<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class FacturacionProgresoEvent implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /**
     * @param float $porcentaje Porcentaje de avance (0 a 100)
     * @param int $procesados Socios procesados hasta el momento
     * @param int $total Total de socios a procesar
     * @param string $estado 'iniciando' | 'procesando' | 'completado' | 'error'
     * @param int $cargosGenerados Cantidad de cargos nuevos generados
     * @param array $errores Lista de incidencias reportadas
     * @param string|null $mensaje Mensaje informativo para la UI
     * @param string|null $fecha Fecha de facturación
     */
    public function __construct(
        public float $porcentaje,
        public int $procesados,
        public int $total,
        public string $estado = 'procesando',
        public int $cargosGenerados = 0,
        public array $errores = [],
        public ?string $mensaje = null,
        public ?string $fecha = null,
    ) {}

    /**
     * Canal público de transmisión.
     *
     * @return array<int, \Illuminate\Broadcasting\Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel('facturacion-mensual'),
        ];
    }

    /**
     * Nombre del evento para Laravel Echo.
     */
    public function broadcastAs(): string
    {
        return 'progreso-facturacion';
    }

    /**
     * Datos transmitidos al cliente WebSocket.
     */
    public function broadcastWith(): array
    {
        return [
            'porcentaje' => round($this->porcentaje, 2),
            'procesados' => $this->procesados,
            'total' => $this->total,
            'estado' => $this->estado,
            'cargosGenerados' => $this->cargosGenerados,
            'errores' => $this->errores,
            'mensaje' => $this->mensaje,
            'fecha' => $this->fecha,
        ];
    }
}
