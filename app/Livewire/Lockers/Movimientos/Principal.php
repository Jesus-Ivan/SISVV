<?php

namespace App\Livewire\Lockers\Movimientos;

use App\Models\MovimientoAuditoria;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Principal extends Component
{
    use WithPagination;

    // Propiedades para la búsqueda de movimientos
    public $search = '';
    public $date_search;

    // Hook al inicio de vida del componente
    public function mount()
    {
        $this->date_search = now()->toDateString();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingDateSearch(): void
    {
        $this->resetPage();
    }

    #[Computed()]
    public function movimientos()
    {
        $term = trim((string) $this->search);

        return MovimientoAuditoria::query()
            ->where('entidad_tipo', 'Locker')
            ->whereIn('tipo_movimiento', MovimientoAuditoria::TIPOS_LOCKER)
            ->when($term !== '', function ($query) use ($term) {
                $like = "%{$term}%";
                $query->where(function ($sub) use ($like) {
                    $sub->where('id_socio', 'like', $like)
                        ->orWhere('socio_nombre', 'like', $like)
                        ->orWhere('descripcion', 'like', $like)
                        ->orWhere('usuario_nombre', 'like', $like)
                        ->orWhere('datos_nuevos->nombre_asignado', 'like', $like)
                        ->orWhere('datos_anteriores->nombre_asignado', 'like', $like)
                        ->orWhere('datos_nuevos->numero', 'like', $like)
                        ->orWhere('datos_anteriores->numero', 'like', $like);
                });
            })
            ->when($this->date_search, function ($query) {
                $query->whereDate('created_at', $this->date_search);
            })
            ->latest('id')
            ->paginate(10);
    }

    public function datosLocker(MovimientoAuditoria $mov): array
    {
        $anteriores = is_array($mov->datos_anteriores) ? $mov->datos_anteriores : [];
        $nuevos = is_array($mov->datos_nuevos) ? $mov->datos_nuevos : [];

        if ($mov->tipo_movimiento === MovimientoAuditoria::TIPO_TRANSFERENCIA_LOCKER) {
            $numOrig = $anteriores['numero'] ?? null;
            $secOrig = $anteriores['seccion'] ?? null;
            $numDest = $nuevos['numero'] ?? null;
            $secDest = $nuevos['seccion'] ?? null;

            if ($numOrig !== null && $numDest !== null) {
                $seccion = ($secOrig === $secDest)
                    ? (string) ($secDest ?? '')
                    : trim("{$secOrig} → {$secDest}");

                return [
                    'numero'  => "#{$numOrig} → #{$numDest}",
                    'seccion' => $seccion,
                ];
            }
        }

        $numero = $nuevos['numero'] ?? $anteriores['numero'] ?? null;
        $seccion = $nuevos['seccion'] ?? $anteriores['seccion'] ?? null;

        return [
            'numero'  => $numero !== null ? "#{$numero}" : "Locker #{$mov->entidad_id}",
            'seccion' => (string) ($seccion ?? ''),
        ];
    }

    public function formatearLocker(MovimientoAuditoria $mov): string
    {
        $datos = $this->datosLocker($mov);

        return $datos['seccion'] !== ''
            ? "{$datos['numero']} - {$datos['seccion']}"
            : $datos['numero'];
    }

    public function formatearTitular(MovimientoAuditoria $mov): string
    {
        $anteriores = is_array($mov->datos_anteriores) ? $mov->datos_anteriores : [];
        $nuevos = is_array($mov->datos_nuevos) ? $mov->datos_nuevos : [];

        if ($mov->tipo_movimiento === MovimientoAuditoria::TIPO_REMOCION_INTEGRANTE_LOCKER) {
            $ant = $anteriores['nombre_asignado'] ?? null;
            $nvo = $nuevos['nombre_asignado'] ?? $mov->socio_nombre ?? null;
            if ($ant && $nvo) {
                return "{$ant} → {$nvo}";
            }
        }

        return $nuevos['nombre_asignado']
            ?? $anteriores['nombre_asignado']
            ?? $mov->socio_nombre
            ?? '—';
    }

    public function etiquetaMovimiento(string $tipo): array
    {
        return match ($tipo) {
            MovimientoAuditoria::TIPO_ASIGNACION_LOCKER => [
                'label' => 'ASIGNACIÓN',
                'class' => 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-300',
            ],
            MovimientoAuditoria::TIPO_BAJA_LOCKER => [
                'label' => 'BAJA',
                'class' => 'bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-300',
            ],
            MovimientoAuditoria::TIPO_TRANSFERENCIA_LOCKER => [
                'label' => 'TRANSFERENCIA',
                'class' => 'bg-blue-100 text-blue-800 dark:bg-blue-900 dark:text-blue-300',
            ],
            MovimientoAuditoria::TIPO_MANTENIMIENTO_LOCKER => [
                'label' => 'MANTENIMIENTO',
                'class' => 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-300',
            ],
            MovimientoAuditoria::TIPO_SALIDA_MANTENIMIENTO_LOCKER => [
                'label' => 'SALIDA MANTENIMIENTO',
                'class' => 'bg-teal-100 text-teal-800 dark:bg-teal-900 dark:text-teal-300',
            ],
            MovimientoAuditoria::TIPO_REMOCION_INTEGRANTE_LOCKER => [
                'label' => 'REMOCIÓN INTEGRANTE',
                'class' => 'bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-300',
            ],
            default => [
                'label' => $tipo,
                'class' => 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300',
            ],
        };
    }

    public function render()
    {
        return view('livewire.lockers.movimientos.principal');
    }
}
