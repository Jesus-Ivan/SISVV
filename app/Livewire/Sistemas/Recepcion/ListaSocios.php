<?php

namespace App\Livewire\Sistemas\Recepcion;

use App\Models\Socio;
use App\Models\SocioCuota;
use App\Services\LockerService;
use App\Services\SocioService;
use Illuminate\Support\Facades\DB;
use Livewire\Component;
use Livewire\WithPagination;

class ListaSocios extends Component
{
    use WithPagination;
    public $search;

    public function updated($search)
    {
        $this->resetPage();
    }

    //Marca a un socio eliminado utilizando SoftDeleted
    public function deleteSocio($id)
    {
        $socioService = app(SocioService::class);
        $socioService->bajaDefinitiva($id, 'Baja definitiva desde lista de socios');
    }

    //Restaura a un socio eliminado 
    public function restoreSocio($id)
    {
        $socioService = app(SocioService::class);
        $socioService->reactivar($id, [], auth()->user()?->name, 'Reactivación desde lista de socios');
    }

    // Alterna la autorización de firma a un socio (habilitar / deshabilitar)
    public function toggleFirma($id)
    {
        $socioService = app(SocioService::class);
        $nuevoEstado = $socioService->toggleFirma($id);

        $estadoTexto = $nuevoEstado ? 'habilitada' : 'deshabilitada';
        session()->flash('success', "Firma {$estadoTexto} exitosamente para el socio #{$id}.");
    }

    //Para socios que se encuentran eliminados, mostrar unicamente cargos pendientes
    public function generarEdoCuenta($id)
    {
        $socio = $id;
        $tipo = 'P';
        $vista = 'ORD';
        $fInicio = '2000-01-01';
        $fFin = now()->format('Y-m-d');
        $option = 's';

        return route('recepcion.estado.reporte', [
            'socio' => $socio,
            'tipo' => $tipo,
            'vista' => $vista,
            'fInicio' => $fInicio,
            'fFin' => $fFin,
            'option' => $option
        ]);
    }

    public function render()
    {
        $result = Socio::query()
            ->withTrashed()
            ->with('socioMembresia.membresia')
            ->where(function ($q) {
                $q->where('nombre', 'like', '%' . $this->search . '%')
                    ->orwhere('apellido_p', 'like', '%' . $this->search . '%')
                    ->orwhere('apellido_m', 'like', '%' . $this->search . '%')
                    ->orWhere('id', '=', $this->search);
            })
            ->orderBy('id', 'asc')
            ->paginate(10);

        return view('livewire.sistemas.recepcion.socios.lista-socios', [
            'listaSocios' => $result
        ]);
    }
}
