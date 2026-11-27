<?php

namespace App\Livewire\Recepcion;

use App\Livewire\Forms\SocioForm;
use App\Models\IntegrantesSocio;
use App\Models\Membresias;
use App\Models\SocioParentesco;
use App\Models\UserPermisos;
use App\Services\LockerService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;

class SociosEditar extends Component
{
    use WithFileUploads;
    public SocioForm $form;
    public bool $reducirIntegrantes = false;

    #[Locked]
    public ?UserPermisos $permisos;

    #[Computed()]
    public function membresias()
    {
        // Disponibles + las que el socio ya tiene asignadas (aunque disponible=false)
        return Membresias::where('disponible', true)
            ->orWhereIn('clave', $this->form->claves_membresia)
            ->get();
    }

    #[Computed()]
    public function parentescos()
    {
        return SocioParentesco::where('estado', true)->get();
    }

    //Inicializar el componente con los valores, obtenidos desde el controlador
    public function mount($socio, $permisos)
    {
        if (!isset($this->form)) {
            $this->form = new SocioForm($this, 'form');
        }
        $this->form->setSocio($socio);
        $this->form->setIntegrantes($socio);
        //Obtenemos los permisos opcionales
        $this->permisos = $permisos;
    }

    //Se ejecuta cada vez que cambian las membresias seleccionadas, para restringir el registro de integrantes
    public function comprobarMembresias(): void
    {
        $this->form->comprobarMultiples();
    }

    //Creamos un miembro de la membresia de forma temporal
    public function agregarMiembro()
    {
        $this->form->crearMiembro();
    }

    //Elimina al miembro en funcion del atributo temporal
    public function borrarMiembro($temp)
    {
        $this->form->quitarMiembro($temp);
    }

    //Establecer en el formulario, el miembro a editar
    public function editarMiembro($integrante)
    {
        $this->form->editMiembro($integrante);
    }

    //Salir del modo de edicion del miembro
    public function cancelarEdicion()
    {
        $this->form->cleanEdit();
    }

    //Guardar la edicion de los cambios del integrante del socio
    public function confirmarEdicion($index_interante_BD)
    {
        try {
            $this->form->confirmEdit($index_interante_BD);
            session()->flash('success', "Integrante actualizado correctamente");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $th) {
            session()->flash('fail', $th->getMessage());
        }
        //emitir evento para mostrar el action-message
        $this->dispatch('open-action-message');
    }

    public function confirmarEliminacion()
    {
        try {
            $this->form->confirmDelete();
            session()->flash('success', "Integrante eliminado correctamente");
        } catch (\Throwable $th) {
            session()->flash('fail', $th->getMessage());
        }
        //emitir evento para mostrar el action-message
        $this->dispatch('open-action-message');
        //Emitir evento para cerrar el modal
        $this->dispatch('close-modal');
    }

    //Se ejecuta desde el front, para guardar cambios del socio
    public function saveSocio()
    {
        //Si no hay membresias seleccionadas, delegamos a actualizarSocio para que
        //la validacion del formulario muestre el error correspondiente
        if (empty($this->form->claves_membresia)) {
            $this->actualizarSocio();
            return;
        }

        $totalIntegrantes = IntegrantesSocio::where('id_socio', $this->form->socio->id)->count();

        if ($this->revisarPerdidaIntegrantes()) {
            // Todas individuales y < 2: se perderán TODOS los integrantes
            $this->reducirIntegrantes = false;
            $this->dispatch('open-modal', name: 'modalAdvertencia');
        } elseif ($this->form->esDobleIndividual() && $totalIntegrantes > 1) {
            // Doble individual con más de 1 integrante: se reducirá a 1
            $this->reducirIntegrantes = true;
            $this->dispatch('open-modal', name: 'modalAdvertencia');
        } else {
            $this->actualizarSocio();
        }
    }

    public function confirmarActualizacion()
    {
        try {
            if ($this->reducirIntegrantes) {
                $this->form->reducirIntegrantes();
            } else {
                $this->form->confirmUpdate();
            }
            session()->flash('success', "Socio actualizado con exito");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $th) {
            session()->flash('fail', $th->getMessage());
        }
        $this->reducirIntegrantes = false;
        $this->dispatch('close-modal');
        $this->dispatch('open-action-message');
    }

    private function actualizarSocio()
    {
        //Intentamos guardar cambios al socio con el objeto del form
        try {
            $this->form->update();
            //Enviamos flash message, al action-message
            session()->flash('success', "Socio actualizado con exito");
        } catch (ValidationException $e) {
            //Si es una excepcion de validacion, volverla a lanzar a la vista
            throw $e;
        } catch (\Throwable $th) {
            //Enviamos flash message, al action-message (En cualquier otro caso de excepcion)
            session()->flash('fail', $th->getMessage());
        }
        //emitir evento para mostrar el action-message
        $this->dispatch('open-action-message');
    }
    //Determina si al guardar se perderan los integrantes (todas las membresias activas quedarian INDIVIDUAL y menos de 2)
    private function revisarPerdidaIntegrantes(): bool
    {
        $totalIntegrantes = \App\Models\IntegrantesSocio::where('id_socio', $this->form->socio->id)->count();
        if ($totalIntegrantes === 0) {
            return false;
        }

        $socioService = app(\App\Services\SocioService::class);
        $individualesCount = 0;
        $hayActivas = false;
        foreach ($this->form->claves_membresia as $clave) {
            $estado = $this->form->estados_membresia[$clave] ?? 'MEN';
            if ($estado === 'CAN') {
                continue;
            }
            $hayActivas = true;
            if (!$socioService->esMembresiaIndividual((string) $clave)) {
                return false; // tiene al menos una no-individual → no se pierden integrantes
            }
            $individualesCount++;
        }

        if (!$hayActivas) {
            // Todas en CAN (baja temporal): evaluar únicamente la membresía de mayor costo remanente
            $claveMayorCosto = $socioService->obtenerMembresiaMayorCosto($this->form->socio->id);
            return $claveMayorCosto ? $socioService->esMembresiaIndividual($claveMayorCosto) : false;
        }

        // Solo se perderían los integrantes si todas son individuales Y hay menos de 2
        return $individualesCount < 2;
    }

    public function registrarIntegrante()
    {
        try {
            $this->form->registerIntegrante();
            session()->flash('success', "Integrante registrado correctamente");
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $th) {
            session()->flash('fail', $th->getMessage());
        }
        //emitir evento para mostrar el action-message
        $this->dispatch('open-action-message');
    }

    public function eliminarIntegrante($integrante)
    {
        $this->form->selectMiembro($integrante);
        $this->dispatch('open-modal',  name: 'modalEliminar'); //ABRIMOS EL MODAL PARA PODER ELIMINAR
    }

    public function render()
    {
        return view('livewire.recepcion.socios-editar');
    }
}
