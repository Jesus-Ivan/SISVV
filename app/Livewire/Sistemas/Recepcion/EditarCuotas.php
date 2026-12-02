<?php

namespace App\Livewire\Sistemas\Recepcion;

use App\Models\Socio;
use App\Services\CuotaService;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Locked;
use Livewire\Component;

class EditarCuotas extends Component
{
    #[Locked]
    public Socio $socio;

    public array $cuotas = [];
    public ?string $mensajeSuccess = null;
    public ?string $mensajeError = null;

    public function mount(Socio $socio): void
    {
        $this->socio = $socio->load('cuotasMembresia.cuota');
        $this->cargarCuotas();
    }

    public function limpiar(int $index): void
    {
        $this->cuotas[$index]['monto_personalizado'] = null;
    }

    public function limpiarTexto(int $index): void
    {
        $this->cuotas[$index]['texto_concepto'] = null;
        $this->cuotas[$index]['posicion_texto'] = 'izquierda';
    }

    public function guardar(): void
    {
        $this->mensajeSuccess = null;
        $this->mensajeError = null;

        $this->validate([
            'cuotas.*.monto_personalizado' => 'nullable|numeric|min:0|max:99999999.99',
            'cuotas.*.texto_concepto'      => 'nullable|string|max:100',
            'cuotas.*.posicion_texto'      => 'nullable|in:izquierda,derecha',
        ], [
            'cuotas.*.monto_personalizado.numeric' => 'El precio personalizado debe ser un número.',
            'cuotas.*.monto_personalizado.min'     => 'El precio personalizado no puede ser negativo.',
            'cuotas.*.monto_personalizado.max'     => 'El precio personalizado no puede exceder $99,999,999.99.',
            'cuotas.*.texto_concepto.max'          => 'El texto no puede superar 100 caracteres.',
        ]);

        try {
            $cuotaService = app(CuotaService::class);
            $actor = auth()->user()?->name ?? 'Sistemas';

            DB::transaction(function () use ($cuotaService, $actor) {
                foreach ($this->cuotas as $cuota) {
                    $monto = ($cuota['monto_personalizado'] ?? '') !== '' ? (float) $cuota['monto_personalizado'] : null;
                    $texto = ($cuota['texto_concepto'] ?? '') !== '' ? trim($cuota['texto_concepto']) : null;
                    $posicion = $texto ? ($cuota['posicion_texto'] ?? 'izquierda') : null;

                    $cuotaService->actualizarMontoPersonalizado(
                        $cuota['id'],
                        $monto,
                        $texto,
                        $posicion,
                        $actor
                    );
                }
            });

            $this->cargarCuotas();
            $this->mensajeSuccess = 'Cuotas actualizadas correctamente.';
            session()->flash('success', $this->mensajeSuccess);
        } catch (\Throwable $e) {
            $this->mensajeError = 'Ocurrió un error al guardar: ' . $e->getMessage();
            session()->flash('fail', $this->mensajeError);
        }
    }

    private function cargarCuotas(): void
    {
        $this->cuotas = $this->socio
            ->socioCuotas()
            ->with('cuota')
            ->get()
            ->map(fn($sc) => [
                'id'                  => $sc->id,
                'descripcion'         => $sc->cuota?->descripcion ?? "Cuota #{$sc->id_cuota}",
                'tipo'                => $sc->cuota?->tipo ?? '—',
                'clave_membresia'     => $sc->cuota?->clave_membresia,
                'monto_base'          => $sc->cuota?->monto ?? 0,
                'monto_personalizado' => $sc->monto_personalizado,
                'texto_concepto'      => $sc->texto_concepto,
                'posicion_texto'      => $sc->posicion_texto ?? 'izquierda',
            ])
            ->toArray();
    }

    public function render()
    {
        return view('livewire.sistemas.recepcion.editar-cuotas');
    }
}
