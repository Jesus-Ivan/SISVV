<?php

namespace App\Livewire\Almacen\Productos;

use App\Constants\AlmacenConstants;
use App\Livewire\Forms\ProductoForm;
use App\Models\Bodega;
use App\Models\Grupos;
use App\Models\GruposModificadores;
use App\Models\Insumo;
use App\Models\Producto;
use App\Models\PuntoVenta;
use App\Models\Subgrupos;
use App\Models\ZonaImpresion;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

class EditarProducto extends Component
{
    use WithFileUploads;

    public ProductoForm $form;

    public function mount($clave)
    {
        //Buscar el producto
        $producto = Producto::with('bodega', 'zonasImpresion')->find($clave);
        $zonas = ZonaImpresion::all()->toArray();
        if ($producto) {
            //Setar los valores editables en el form
            $this->form->setValues($producto);
            $queryPv = PuntoVenta::where('inventariable', true);
            if (\Illuminate\Support\Facades\Schema::hasColumn('puntos_venta', 'activo')) {
                $queryPv->where('activo', true);
            }
            $puntos = $queryPv->get()->toArray();

            $bodegas = Bodega::activas()
                ->where('tipo', AlmacenConstants::BODEGA_INTER_KEY)
                ->where('naturaleza', AlmacenConstants::INSUMOS_KEY)
                ->get()
                ->toArray();
            $this->form->setProductoBodega($puntos, $bodegas, $producto->bodega);
            $this->form->setProductoZona($zonas, $producto->zonasImpresion);
        } else {
            //redirigir al usuario en caso de no existir la presentacion
            $this->redirectRoute('almacen.productos');
        }
    }

    #[Computed()]
    public function subgrupos()
    {
        return Subgrupos::where('id_grupo', $this->form->id_grupo)
            ->orderBy('descripcion', 'ASC')
            ->get();
    }

    #[Computed()]
    public function grupos()
    {
        $result = Grupos::where('tipo', AlmacenConstants::PRODUCTOS_KEY)
            ->orderBy('descripcion', 'ASC')
            ->get();
        return $result;
    }

    #[On('selected-receta')]
    public function onSelectedReceta($clave_insumo)
    {
        $insumo = Insumo::with('unidad')
            ->where('clave', $clave_insumo)
            ->first();
        $this->form->agregarInsumoReceta($insumo);
    }
    public function eliminarInsumo($index)
    {
        //Marcar como eliminado, el insumo de la receta
        $this->form->marcarInsumo($index);
    }

    #[On('selected-grupo')]
    public function onSelectedGrupo($id_grupo_insumo)
    {
        //Buscar el grupo de modificador
        $grupo = GruposModificadores::find($id_grupo_insumo);
        //si existe
        if ($grupo) {
            //Agregarlo al array del formulario
            $this->form->agregarGrupoModificador($grupo);
        }
    }
    public function eliminarGrupo($index)
    {
        //Marcar como eliminado, el grupo de modificador
        $this->form->marcarGrupo($index);
    }

    #[On('selected-producto')]
    public function onSelectedProducto($clave)
    {
        //Buscar el producto (posible modificador)
        $producto = Producto::find($clave);
        //si existe
        if ($producto) {
            //Agregarlo al array del formulario
            $this->form->agregarProducto($producto);
        }
    }

    public function eliminarProductoModif($index)
    {
        //marcar como eliminado el modificador
        $this->form->marcarProducto($index);
    }

    public function actualizarTotal()
    {
        $this->form->recalcularSubtotales();
    }

    public function guardar()
    {
        try {
            DB::transaction(function () {
                //Guardar cambios del producto
                $this->form->actualizarProducto();
            }, 2);
            //En caso de exito, redirigir al usuario.
            $this->redirectRoute('almacen.productos');
        } catch (ValidationException $th) {
            //Lanzar la excepcion de validacion a la vista
            throw $th;
        } catch (Exception $e) {
            session()->flash('fail', $e->getMessage());
            //Evento para abrir el alert
            $this->dispatch('open-action-message');
        }
    }

    public function changedPrecio()
    {
        $this->form->calcularPrecioIva();
    }

    public function changedIva()
    {
        $this->form->calcularPrecioIva();
    }
    public function changedPrecioIva()
    {
        $this->form->calcularPrecioSinIva();
    }


    public function render()
    {
        return view('livewire.almacen.productos.editar-producto');
    }
}
