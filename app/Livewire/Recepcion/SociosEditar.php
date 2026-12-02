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
    public ?int $limiteIntegrantesResultante = null;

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
        $limiteResultante = $this->calcularLimiteIntegrantesAlGuardar();

        if ($totalIntegrantes > 0 && $limiteResultante === 0) {
            // Límite efectivo 0: se perderán TODOS los integrantes
            $this->reducirIntegrantes = false;
            $this->limiteIntegrantesResultante = 0;
            $this->dispatch('open-modal', name: 'modalAdvertencia');
        } elseif ($totalIntegrantes > 0 && $limiteResultante !== null && $totalIntegrantes > $limiteResultante) {
            // Límite efectivo N >= 1 con excedentes: se conservarán únicamente los primeros N
            $this->reducirIntegrantes = true;
            $this->limiteIntegrantesResultante = $limiteResultante;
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
        $this->limiteIntegrantesResultante = null;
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

    /**
     * Calcula el límite efectivo de integrantes resultante tras guardar los cambios actuales,
     * respetando limite_integrantes_excepcion del socio. Retorna null si no hay límite.
     */
    private function calcularLimiteIntegrantesAlGuardar(): ?int
    {
        $socioService = app(\App\Services\SocioService::class);
        $clavesActivas = [];

        foreach ($this->form->claves_membresia as $clave) {
            $estado = $this->form->estados_membresia[$clave] ?? 'MEN';
            if ($estado === 'CAN') {
                continue;
            }
            $clavesActivas[] = (string) $clave;
        }

        if (empty($clavesActivas)) {
            // Todas en CAN (baja temporal): evaluar únicamente la membresía de mayor costo remanente
            $claveMayorCosto = $socioService->obtenerMembresiaMayorCosto($this->form->socio->id);
            return $claveMayorCosto
                ? $socioService->calcularLimiteEfectivoIntegrantes($this->form->socio, [$claveMayorCosto])
                : null;
        }

        return $socioService->calcularLimiteEfectivoIntegrantes($this->form->socio, $clavesActivas);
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
