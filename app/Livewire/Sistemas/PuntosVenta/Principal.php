<?php

namespace App\Livewire\Sistemas\PuntosVenta;

use App\Constants\AlmacenConstants;
use App\Models\Bodega;
use App\Models\Caja;
use App\Models\Producto;
use App\Models\ProductoBodega;
use App\Models\ProductoZona;
use App\Models\PuntoVenta;
use App\Models\ZonaImpresion;
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Principal extends Component
{
    use WithPagination;

    public $search = '';
    public $filtro_estado = 'todos'; // 'todos', 'activos', 'ocultos'

    // Modales
    public $modalCrear = false;
    public $modalEditar = false;

    // Campos para creación
    public $clave = '';
    public $nombre = '';
    public $inventariable = true;
    public $activo = true;
    public $id_zona_impresion = '';
    public $asociar_recetas = true;
    public $asociar_impresora = true;

    // Campos para edición
    public $puntoSeleccionado = null;
    public $edit_clave = '';
    public $edit_nombre = '';
    public $edit_inventariable = true;
    public $edit_activo = true;

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function updatedFiltroEstado()
    {
        $this->resetPage();
    }

    #[Computed()]
    public function zonasImpresion()
    {
        return ZonaImpresion::all();
    }

    #[Computed()]
    public function puntosVenta()
    {
        // Garantizar columna activo si aún no corre la migración
        if (Schema::hasTable('puntos_venta') && !Schema::hasColumn('puntos_venta', 'activo')) {
            Schema::table('puntos_venta', function (Blueprint $table) {
                $table->boolean('activo')->default(true);
            });
        }

        return PuntoVenta::query()
            ->when($this->search, function ($query) {
                $query->where(function ($q) {
                    $q->where('clave', 'like', '%' . $this->search . '%')
                      ->orWhere('nombre', 'like', '%' . $this->search . '%');
                });
            })
            ->when($this->filtro_estado === 'activos', function ($query) {
                $query->where('activo', true);
            })
            ->when($this->filtro_estado === 'ocultos', function ($query) {
                $query->where('activo', false);
            })
            ->orderBy('clave', 'asc')
            ->paginate(10);
    }

    public function abrirModalCrear()
    {
        $this->reset(['clave', 'nombre', 'inventariable', 'activo', 'id_zona_impresion', 'asociar_recetas', 'asociar_impresora']);
        $this->inventariable = true;
        $this->activo = true;
        $this->asociar_recetas = true;
        $this->asociar_impresora = true;

        $primeraZona = ZonaImpresion::first();
        if ($primeraZona) {
            $this->id_zona_impresion = $primeraZona->id;
        }

        $this->resetValidation();
        $this->modalCrear = true;
    }

    public function cerrarModalCrear()
    {
        $this->modalCrear = false;
    }

    public function guardarPuntoVenta()
    {
        $this->clave = strtoupper(trim($this->clave));
        $this->nombre = strtoupper(trim($this->nombre));

        $this->validate([
            'clave' => 'required|string|alpha_num|max:10|unique:puntos_venta,clave',
            'nombre' => 'required|string|max:80',
            'inventariable' => 'boolean',
            'activo' => 'boolean',
            'id_zona_impresion' => 'nullable|exists:zonas_impresion,id',
        ], [
            'clave.required' => 'La clave es obligatoria.',
            'clave.unique' => 'Esta clave de punto de venta ya está registrada.',
            'clave.alpha_num' => 'La clave solo debe contener letras y números.',
            'clave.max' => 'La clave no debe superar los 10 caracteres.',
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.max' => 'El nombre no debe superar los 80 caracteres.',
        ]);

        $claveBodega = 'stock_' . strtolower($this->clave);

        try {
            // Asegurar que la columna activo exista en puntos_venta
            if (Schema::hasTable('puntos_venta') && !Schema::hasColumn('puntos_venta', 'activo')) {
                Schema::table('puntos_venta', function (Blueprint $table) {
                    $table->boolean('activo')->default(true);
                });
            }

            // Si existe la tabla stocks y no tiene la columna, agregarla FUERA de la transacción DDL
            if (Schema::hasTable('stocks') && !Schema::hasColumn('stocks', $claveBodega)) {
                Schema::table('stocks', function (Blueprint $table) use ($claveBodega) {
                    $table->decimal($claveBodega, 10, 3)->default(0);
                });
            }

            DB::transaction(function () use ($claveBodega) {
                // 1. Crear el punto de venta
                PuntoVenta::create([
                    'clave' => $this->clave,
                    'nombre' => $this->nombre,
                    'inventariable' => (bool)$this->inventariable,
                    'activo' => (bool)$this->activo,
                ]);

                // 2. Crear o actualizar la bodega asociada
                $bodegaExiste = Bodega::where('clave', $claveBodega)->first();
                if (!$bodegaExiste) {
                    Bodega::create([
                        'clave' => $claveBodega,
                        'descripcion' => $this->nombre,
                        'tipo' => AlmacenConstants::BODEGA_INTER_KEY,
                        'naturaleza' => AlmacenConstants::INSUMOS_KEY,
                    ]);
                } else {
                    $bodegaExiste->update([
                        'descripcion' => $this->nombre,
                        'tipo' => AlmacenConstants::BODEGA_INTER_KEY,
                        'naturaleza' => AlmacenConstants::INSUMOS_KEY,
                    ]);
                }

                // 3. Si es inventariable y se eligió asociar a recetas existentes (optimizado por lotes)
                if ($this->inventariable && $this->asociar_recetas) {
                    $productosConReceta = Producto::has('receta')->pluck('clave');
                    $existentes = ProductoBodega::where('clave_punto', $this->clave)
                        ->pluck('clave_producto')
                        ->flip()
                        ->toArray();

                    $now = now();
                    $registrosBodega = [];
                    foreach ($productosConReceta as $prodClave) {
                        if (!isset($existentes[$prodClave])) {
                            $registrosBodega[] = [
                                'clave_producto' => $prodClave,
                                'clave_punto' => $this->clave,
                                'clave_bodega' => $claveBodega,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if (!empty($registrosBodega)) {
                        foreach (array_chunk($registrosBodega, 200) as $chunk) {
                            DB::table('productos_bodegas')->insert($chunk);
                        }
                    }
                }

                // 4. Si se especificó zona de impresión y se eligió asociar productos print_default (optimizado por lotes)
                if ($this->asociar_impresora && !empty($this->id_zona_impresion)) {
                    $productosPrint = Producto::where('print_default', 1)->pluck('clave');
                    $existentesZona = ProductoZona::where('clave_punto', $this->clave)
                        ->pluck('clave_producto')
                        ->flip()
                        ->toArray();

                    $now = now();
                    $registrosZona = [];
                    foreach ($productosPrint as $prodClave) {
                        if (!isset($existentesZona[$prodClave])) {
                            $registrosZona[] = [
                                'clave_producto' => $prodClave,
                                'clave_punto' => $this->clave,
                                'id_zona' => (int)$this->id_zona_impresion,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }

                    if (!empty($registrosZona)) {
                        foreach (array_chunk($registrosZona, 200) as $chunk) {
                            DB::table('productos_zonas_impresion')->insert($chunk);
                        }
                    }
                }
            });

            session()->flash('success', "Punto de venta '{$this->nombre}' ({$this->clave}) registrado exitosamente.");
            $this->modalCrear = false;
        } catch (Exception $e) {
            session()->flash('error', 'Error al crear punto de venta: ' . $e->getMessage());
        }
    }

    public function toggleVisibilidad($clave)
    {
        $pv = PuntoVenta::find($clave);
        if (!$pv) {
            session()->flash('error', 'Punto de venta no encontrado.');
            return;
        }

        try {
            $nuevoEstado = !$pv->activo;

            // Si se va a ocultar/deshabilitar, verificar que no exista una caja abierta
            if (!$nuevoEstado) {
                $cajaAbierta = Caja::with('users')
                    ->where('clave_punto_venta', $pv->clave)
                    ->whereNull('fecha_cierre')
                    ->first();

                if ($cajaAbierta) {
                    $cajero = $cajaAbierta->users ? $cajaAbierta->users->name : "ID {$cajaAbierta->id_usuario}";
                    session()->flash('error', "No se puede ocultar el punto de venta '{$pv->nombre}' ({$pv->clave}) porque tiene una caja abierta (Corte #{$cajaAbierta->corte}, abierta por {$cajero} desde {$cajaAbierta->fecha_apertura}). Debe realizar el corte de caja antes de ocultarlo.");
                    return;
                }
            }

            $pv->activo = $nuevoEstado;
            $pv->save();

            $texto = $nuevoEstado ? 'visible para los usuarios' : 'oculto en el sistema';
            session()->flash('success', "El punto de venta '{$pv->nombre}' ({$pv->clave}) ahora está {$texto}.");
        } catch (Exception $e) {
            session()->flash('error', 'Error al cambiar visibilidad: ' . $e->getMessage());
        }
    }

    public function abrirModalEditar($clave)
    {
        $pv = PuntoVenta::find($clave);
        if (!$pv) {
            session()->flash('error', 'Punto de venta no encontrado.');
            return;
        }

        $this->puntoSeleccionado = $pv;
        $this->edit_clave = $pv->clave;
        $this->edit_nombre = $pv->nombre;
        $this->edit_inventariable = (bool)$pv->inventariable;
        $this->edit_activo = (bool)$pv->activo;

        $this->resetValidation();
        $this->modalEditar = true;
    }

    public function cerrarModalEditar()
    {
        $this->modalEditar = false;
    }

    public function actualizarPuntoVenta()
    {
        $this->edit_nombre = strtoupper(trim($this->edit_nombre));

        $this->validate([
            'edit_nombre' => 'required|string|max:80',
            'edit_inventariable' => 'boolean',
            'edit_activo' => 'boolean',
        ], [
            'edit_nombre.required' => 'El nombre es obligatorio.',
            'edit_nombre.max' => 'El nombre no debe superar los 80 caracteres.',
        ]);

        try {
            $pv = PuntoVenta::find($this->edit_clave);
            if (!$pv) {
                session()->flash('error', 'Punto de venta no encontrado.');
                return;
            }

            // Si se intenta deshabilitar y actualmente está activo, verificar caja abierta
            if (!$this->edit_activo && $pv->activo) {
                $cajaAbierta = Caja::with('users')
                    ->where('clave_punto_venta', $pv->clave)
                    ->whereNull('fecha_cierre')
                    ->first();

                if ($cajaAbierta) {
                    $cajero = $cajaAbierta->users ? $cajaAbierta->users->name : "ID {$cajaAbierta->id_usuario}";
                    session()->flash('error', "No se puede ocultar el punto de venta '{$pv->nombre}' ({$pv->clave}) porque tiene una caja abierta (Corte #{$cajaAbierta->corte}, abierta por {$cajero} desde {$cajaAbierta->fecha_apertura}). Debe realizar el corte de caja antes de ocultarlo.");
                    return;
                }
            }

            DB::transaction(function () use ($pv) {
                $pv->nombre = $this->edit_nombre;
                $pv->inventariable = (bool)$this->edit_inventariable;
                $pv->activo = (bool)$this->edit_activo;
                $pv->save();

                // Sincronizar descripción de la bodega asociada
                $claveBodega = 'stock_' . strtolower($this->edit_clave);
                $bodega = Bodega::where('clave', $claveBodega)->first();
                if ($bodega) {
                    $bodega->descripcion = $this->edit_nombre;
                    $bodega->save();
                }
            });

            session()->flash('success', "Punto de venta '{$this->edit_clave}' actualizado correctamente.");
            $this->modalEditar = false;
        } catch (Exception $e) {
            session()->flash('error', 'Error al actualizar: ' . $e->getMessage());
        }
    }

    public function render()
    {
        return view('livewire.sistemas.puntos-venta.principal');
    }
}
