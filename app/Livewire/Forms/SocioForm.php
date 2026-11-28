<?php

namespace App\Livewire\Forms;

use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\Locker;
use App\Models\Membresias;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\SocioMembresia;
use App\Services\LockerService;
use App\Services\SocioService;
use App\Services\IntegranteService;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Validate;
use Livewire\Form;

class SocioForm extends Form
{
    public $nombre;
    public $apellido_p;
    public $apellido_m;
    public $img_path;
    public $fecha_registro;
    public $estado_civil;
    public $calle;
    public $num_exterior;
    public $num_interior;
    public $colonia;
    public $ciudad;
    public $estado;
    public $codigo_postal;
    public $tel_1;
    public $tel_2;
    public $correo1;
    public $correo2;
    public $correo3;
    public $correo4;
    public $correo5;
    public $curp;
    public $rfc;
    public $clave_membresia;            //Se conserva para el flujo legacy (no se usa en la nueva UI)
    public $claves_membresia = [];      //Array de claves para registro/edicion multi-membresia (checkboxes)
    public $estados_membresia = [];     //Mapa clave_membresia => estado (MEN, INA, ANU) — usado en edicion
    public $claves_originales = [];     //Claves que el socio tenía al abrir el formulario (deshabilita "Seleccionar")
    public $estado_membresia;           //Se conserva para compatibilidad con codigo legacy

    // -- Informacion de los nuevos integrantes -- //
    public $nombre_integrante;
    public $apellido_p_integrante;
    public $apellido_m_integrante;
    public $img_path_integrante;
    public $fecha_nac;
    public $parentesco;
    public $tel_integrante;
    public $integrantes = [];       //Integrantes temporales (utilizado en para crearlos en el registro)

    public $integrantes_BD = [];    //Integrantes que ya estan registrados

    //Parametro opcional, que proviene del componente livewire 'editar-socio.blade.php'
    public ?Socio $socio;

    //--Propiedades axuiliares cuando el usuario hace click para editar un miembro/socio--//
    public $editando_miembro_id;
    public $editando_nombre_integrante;
    public $editando_apellido_p_integrante;
    public $editando_apellido_m_integrante;
    public $editando_fecha_nac;
    public $editando_parentesco;
    public $editando_img_path_integrante;
    public $editando_tel_integrante;

    // Propiedad auxiliar para eliminar un integrante
    public $integrante_eliminar;
    //Propiedad axiliar para definir el bloqueo de registro de integrantes
    public $registro_permitido = false;
    //Propiedad que almacena los lockers del socio (asignados)
    public ?Collection $lockers;

    protected $messages = [
        'clave_membresia.required' => 'Selecciona al menos una membresía.',
        'claves_membresia.required' => 'Selecciona al menos una membresía.',
        'claves_membresia.array' => 'Formato inválido de membresías.',
        'claves_membresia.min' => 'Selecciona al menos una membresía.',
        'claves_membresia.*.distinct' => 'No puedes seleccionar la misma membresía dos veces.',
    ];

    protected $socio_rules = [
        'nombre' => 'required|min:3|max:255',
        'apellido_p' => 'required|min:3|max:100',
        'apellido_m' => 'required|min:3|max:100',
        'fecha_registro' => 'max:20',
        'estado_civil' => 'max:20',
        'calle' => 'max:255',
        'num_exterior' => 'max:20',
        'num_interior' => 'max:20',
        'colonia' => 'max:100',
        'ciudad' => 'max:100',
        'estado' => 'max:100',
        'codigo_postal' => 'max:30',
        'tel_1' => 'max:10',
        'tel_2' => 'max:10',
        'correo1' => 'max:50',
        'correo2' => 'max:50',
        'curp' => 'max:18',
        'rfc' => 'max:13',
    ];

    /**
     * Setear los valores a editar al socio.\
     * Obtiene los lockers del mismo.
     */
    public function setSocio(Socio $socio)
    {
        $this->socio = $socio;

        $this->nombre = $socio->nombre;
        $this->apellido_p = $socio->apellido_p;
        $this->apellido_m = $socio->apellido_m;
        $this->img_path;
        $this->fecha_registro = $socio->fecha_registro;
        $this->estado_civil = $socio->estado_civil;
        $this->calle = $socio->calle;
        $this->num_exterior = $socio->num_exterior;
        $this->num_interior = $socio->num_interior;
        $this->colonia = $socio->colonia;
        $this->ciudad = $socio->ciudad;
        $this->estado = $socio->estado;
        $this->codigo_postal = $socio->codigo_postal;
        $this->tel_1 = $socio->tel_1;
        $this->tel_2 = $socio->tel_2;
        $this->correo1 = $socio->correo1;
        $this->correo2 = $socio->correo2;
        $this->curp = $socio->curp;
        $this->rfc = $socio->rfc;
        $this->lockers = Locker::where('id_socio_actual', $socio->id)->get();

        //Todas las membresías desde socios_membresias (fuente de verdad del estado)
        $todasMembresias = $socio->socioMembresias()->get();

        //Legacy: clave_membresia y estado_membresia apuntan al primer no-CAN (compatibilidad)
        $principal = $socio->socioMembresia;
        $this->clave_membresia = $principal?->clave_membresia;
        $this->estado_membresia = $principal?->estado;

        //Claves para los checkboxes
        $this->claves_membresia = $todasMembresias->pluck('clave_membresia')->unique()->values()->toArray();

        //Guardar las claves originales para deshabilitar "Seleccionar" en membresías ya guardadas
        $this->claves_originales = $this->claves_membresia;

        //Mapa clave => estado: fuente de verdad socios_membresias.estado
        $this->estados_membresia = $todasMembresias->mapWithKeys(
            fn($sm) => [$sm->clave_membresia => $sm->estado]
        )->toArray();

        $this->comprobarMultiples();
    }
    public function setIntegrantes(Socio $socio)
    {
        //Buscamos los integrantes del socio
        $this->integrantes_BD = IntegrantesSocio::where('id_socio', $socio->id)->get();
    }

    public function editMiembro(array $miembro)
    {
        /**
         * Clonamos los atributos del miembro para el modo de edicion
         */
        $this->editando_miembro_id = $miembro['id'];
        $this->editando_nombre_integrante = $miembro['nombre_integrante'];
        $this->editando_apellido_p_integrante = $miembro['apellido_p_integrante'];
        $this->editando_apellido_m_integrante = $miembro['apellido_m_integrante'];
        $this->editando_fecha_nac = $miembro['fecha_nac'];
        $this->editando_parentesco = $miembro['parentesco'];
        $this->editando_tel_integrante = $miembro['tel_integrante'];
    }
    public function selectMiembro(array $miembro)
    {
        //Setear el miembro a eliminar, para el dialog
        $this->integrante_eliminar = $miembro;
    }

    public function cleanEdit()
    {
        $this->reset(
            'editando_miembro_id',
            'editando_nombre_integrante',
            'editando_apellido_p_integrante',
            'editando_apellido_m_integrante',
            'editando_fecha_nac',
            'editando_parentesco',
            'editando_img_path_integrante'
        );
    }

    public function confirmEdit(int $index)
    {
        //Obtenemos la instacia a editar, con base al indice que ocupa en en array.
        $miembro = $this->integrantes_BD[$index];

        //Validamos la informacion que se modifico
        $validated = $this->validate([
            'editando_nombre_integrante' => "required|max:30",
            'editando_apellido_p_integrante' => "required|max:30",
            'editando_apellido_m_integrante' => "required|max:30",
            'editando_fecha_nac' => "max:10",
            'editando_parentesco' => "required|max:20",
            'editando_img_path_integrante' => "max:255",
            'editando_tel_integrante' => "max:10",
        ]);
        //verificamos si existe una imagen cargada en la edicion.
        if ($this->editando_img_path_integrante) {
            //Guardamos la imagen en el servidor y recuperamos su ruta relativa
            $validated['editando_img_path_integrante'] = $this->editando_img_path_integrante->store('fotos/integrantes', 'public');
            //Si existe una anterior, la borramos del servidor 
            if ($miembro->img_path_integrante)
                Storage::disk('public')->delete($miembro->img_path_integrante);
        } else {
            //Dejamos la ruta original de la imagen si no hay una nueva cargada
            $validated['editando_img_path_integrante'] = $miembro->img_path_integrante;
        }
        $miembro->update([
            'nombre_integrante' => $validated['editando_nombre_integrante'],
            'apellido_p_integrante' => $validated['editando_apellido_p_integrante'],
            'apellido_m_integrante' => $validated['editando_apellido_m_integrante'],
            'fecha_nac' => $validated['editando_fecha_nac'],
            'parentesco' => $validated['editando_parentesco'],
            'img_path_integrante' => $validated['editando_img_path_integrante'],
            'tel_integrante' => $validated['editando_tel_integrante'],
        ]);
        $this->cleanEdit();
    }

    /**
     * Confirma la eliminacion del integrante en el modal de recepcion
     */
    public function confirmDelete()
    {
        DB::transaction(function () {
            $this->eliminar_integrante($this->integrante_eliminar, $this->lockers);
        });
        //Buscamos los nuevos integrantes del socio
        $this->setIntegrantes($this->socio);
        //Limipamos el integrante
        $this->reset('integrante_eliminar');
    }

    /**
     * Se confirma la actualizacion de los datos del socio.\
     * Elimina TODOS los integrantes de la membresia.
     */
    public function confirmUpdate()
    {
        DB::transaction(function () {
            //Buscamos todos los integrantes de la membresia
            $integrantes = IntegrantesSocio::where('id_socio', $this->socio->id)->get();

            //Actualizamos la informacion del socio
            $this->update();
            //Recorremos todos los integrantes
            foreach ($integrantes as $integrante) {
                $this->eliminar_integrante($integrante->toArray(), $this->lockers);
            }
            //Buscamos los nuevos integrantes del socio
            $this->setIntegrantes($this->socio);
        });
    }

    /**
     * Elimina los integrantes, excepto el primero registrado.\
     * Actualiza la informacion del socio.
     */
    public function reducirIntegrantes()
    {
        DB::transaction(function () {
            // Conservar solo el integrante más antiguo, eliminar el resto
            $integrantes = IntegrantesSocio::where('id_socio', $this->socio->id)
                ->orderBy('id')->get();

            $this->update();

            //Recorremos todos los integrantes
            foreach ($integrantes->skip(1) as $integrante) {
                $this->eliminar_integrante($integrante->toArray(), $this->lockers);
            }
            //Buscamos los nuevos integrantes del socio
            $this->setIntegrantes($this->socio);
        });
    }

    /**
     * Realiza la eliminación suave del registro del integrante en la BD (soft delete)
     * y reasigna lockers en caso de existir. La imagen se conserva en el servidor.
     */
    public function eliminar_integrante(array $integrante_eliminar, ?Collection $lockers = null)
    {
        $idIntegrante = $integrante_eliminar['id'] ?? null;
        if (!$idIntegrante || !IntegrantesSocio::find($idIntegrante)) {
            return;
        }

        $integranteService = app(IntegranteService::class);
        $integranteService->darDeBaja($idIntegrante, 'Baja de integrante desde formulario de socio');
    }

    //Finalizar registro del socio y guardar toda la informacion, junto con los integrantes
    public function store()
    {
        //Agregamos la fecha del dia actual del registro
        $this->fecha_registro = date('Y-m-d');

        //Reglas del socio sin la clave unica (registro nuevo usa array de membresias)
        $reglas = $this->socio_rules;
        unset($reglas['clave_membresia']);
        $reglas['img_path'] = 'image|max:255';
        //Reglas exclusivas del registro multi-membresia (RF 2.1 / RF 2.6)
        $reglas['claves_membresia'] = 'required|array|min:1';
        $reglas['claves_membresia.*'] = 'string|max:10|distinct';

        $validated = $this->validate($reglas);

        if ($this->img_path) {
            $validated['img_path'] = $this->img_path->store('fotos', 'public');
        }

        unset($validated['clave_membresia'], $validated['claves_membresia']);

        $integrantesPreparados = [];
        foreach ($this->integrantes as $integrante) {
            $ruta = null;
            if (!empty($integrante['img_path_integrante']) && is_object($integrante['img_path_integrante'])) {
                $ruta = $integrante['img_path_integrante']->store('fotos/integrantes', 'public');
            } elseif (!empty($integrante['img_path_integrante']) && is_string($integrante['img_path_integrante'])) {
                $ruta = $integrante['img_path_integrante'];
            }

            $integrantesPreparados[] = [
                'nombre_integrante'     => $integrante['nombre_integrante'],
                'apellido_p_integrante' => $integrante['apellido_p_integrante'],
                'apellido_m_integrante' => $integrante['apellido_m_integrante'] ?? null,
                'fecha_nac'             => $integrante['fecha_nac'] ?? null,
                'parentesco'            => $integrante['parentesco'] ?? null,
                'img_path_integrante'   => $ruta,
                'tel_integrante'        => $integrante['tel_integrante'] ?? null,
            ];
        }

        $actor = auth()->user()?->name ?? 'Recepción';

        app(SocioService::class)->registrarSocio(
            $validated,
            $this->claves_membresia,
            $integrantesPreparados,
            $actor
        );

        $this->reset();
    }

    //Crea un miembro de forma temporal(utilizado en la vista socios-nuevo.blade.php)
    public function crearMiembro()
    {
        if (!$this->registro_permitido) {
            throw new \Exception('La configuración actual de membresías no permite registrar integrantes.');
        }

        if ($this->esDobleIndividual() && count($this->integrantes) >= 1) {
            throw new \Exception('Con dos membresías individuales solo se permite registrar un familiar.');
        }

        //Validamos las entradas
        $validated = $this->validate([
            'nombre_integrante' => "required|max:30",
            'apellido_p_integrante' => "required|max:30",
            'apellido_m_integrante' => "required|max:30",
            'fecha_nac' => "max:10",
            'parentesco' => "required|max:20",
            'img_path_integrante' => "max:255",
            'tel_integrante' => "max:10"
        ]);
        //Agregamos marca de tiempo como id temporal
        $validated['temp'] =  time();
        //Agregramos al array de miembros
        array_push($this->integrantes, $validated);

        //Limpiamos los campos 
        $this->reset('nombre_integrante', 'apellido_p_integrante', 'apellido_m_integrante', 'img_path_integrante', 'fecha_nac', 'parentesco', 'tel_integrante');
    }
    //Elimina un miembro de memoria (utilizado en la vista socios-nuevo.blade.php)
    public function quitarMiembro($temp)
    {
        //Quitamos el miembro correspondiente al $temp
        $this->integrantes = array_filter($this->integrantes, function ($miembro) use ($temp) {
            return $miembro['temp'] != $temp;
        });
    }

    /**
     * Actualiza la informacion del socio aplicando el diff de dropdowns de estado
     */
    public function update()
    {
        $reglas = $this->socio_rules;
        unset($reglas['clave_membresia']);
        $reglas['claves_membresia'] = 'required|array|min:1';
        $reglas['claves_membresia.*'] = 'string|max:10|distinct';
        $reglas['estados_membresia'] = 'array';
        $reglas['estados_membresia.*'] = 'in:MEN,INA,ANU,CAN';

        $validated = $this->validate($reglas);

        if ($this->img_path) {
            $validated['img_path'] = $this->img_path->store('fotos', 'public');
            if ($this->socio->img_path) {
                Storage::disk('public')->delete($this->socio->img_path);
            }
        } else {
            $validated['img_path'] = $this->socio->img_path;
        }
        $actor = auth()->user()?->name ?? 'Recepción';
        $socioService = app(SocioService::class);

        DB::transaction(function () use ($validated, $actor, $socioService) {
            // 1. Sincronizar membresías y cuotas mediante la FSM de SocioService
            $socioService->sincronizarMembresias(
                $this->socio,
                $this->estados_membresia,
                $actor
            );

            // 2. Actualizar datos personales del socio
            unset($validated['clave_membresia'], $validated['claves_membresia'], $validated['estado_membresia'], $validated['estados_membresia']);
            $this->socio->update($validated);

            // 3. Refrescar estado interno del formulario con el estado final en BD
            $this->setSocio($this->socio->fresh());
            $this->setIntegrantes($this->socio->fresh());
        }, 3);
    }

    //Este metodo sirve para registrar un integrante, hacia un socio existente
    public function registerIntegrante()
    {
        $capacidad = app(SocioService::class)->evaluarCapacidadIntegrantes($this->socio);
        if (!$capacidad['permitido']) {
            throw new \Exception($capacidad['motivo'] ?? 'La configuración actual de membresías no permite registrar integrantes.');
        }

        //Validamos las entradas
        $validated = $this->validate([
            'nombre_integrante' => "required|max:50",
            'apellido_p_integrante' => "required|max:50",
            'apellido_m_integrante' => "required|max:50",
            'fecha_nac' => "max:10",
            'parentesco' => "required|max:20",
            'img_path_integrante' => "max:255",
            'tel_integrante' => "max:10",
        ]);
        //Creamos el integrante
        $this->crearIntegranteBD($validated, $this->socio->id);
        //Buscamos los nuevos integrantes del socio
        $this->setIntegrantes($this->socio);
        $this->reset('nombre_integrante', 'apellido_p_integrante', 'apellido_m_integrante', 'fecha_nac', 'parentesco', 'img_path_integrante', 'tel_integrante');
    }

    //Encargada de insertar el registro en la BD y almacenar la imagen
    private function crearIntegranteBD(array $integrante, string|int $socioId)
    {
        $ruta = null;
        if (!empty($integrante['img_path_integrante']) && is_object($integrante['img_path_integrante'])) {
            $ruta = $integrante['img_path_integrante']->store('fotos/integrantes', 'public');
        } elseif (!empty($integrante['img_path_integrante']) && is_string($integrante['img_path_integrante'])) {
            $ruta = $integrante['img_path_integrante'];
        }

        $datos = [
            'nombre_integrante' => $integrante['nombre_integrante'],
            'apellido_p_integrante' => $integrante['apellido_p_integrante'],
            'apellido_m_integrante' => $integrante['apellido_m_integrante'] ?? null,
            'fecha_nac' => $integrante['fecha_nac'] ?? null,
            'parentesco' => $integrante['parentesco'] ?? null,
            'img_path_integrante' => $ruta,
            'tel_integrante' => $integrante['tel_integrante'] ?? null,
        ];

        $integranteService = app(IntegranteService::class);
        return $integranteService->registrar($socioId, $datos);
    }

    //Se ejecuta para saber el nuevo tipo de membresia seleccionada (flujo legacy con un solo dropdown)
    public function comprobar($value)
    {
        //Si el value no es null
        if ($value) {
            //Buscar la membresia
            $membresia = Membresias::find($value);
            //Comprobar si la membresia es individual, sin importar la clave
            if (strpos($membresia->descripcion, "INDIVIDUAL")) {
                //Limpiamos los campos
                $this->reset('nombre_integrante', 'apellido_p_integrante', 'apellido_m_integrante', 'img_path_integrante', 'fecha_nac', 'parentesco', 'integrantes');
                //Deshabilitamos el registro de miembros el formulario
                $this->registro_permitido = false;
            } else {
                $this->registro_permitido = true;
            }
        }
    }

    // Devuelve true si el socio solo tiene membresías INDIVIDUAL activas y son exactamente 2 (regla: 1 familiar permitido)
    public function esDobleIndividual(): bool
    {
        $clavesActivas = !empty($this->estados_membresia)
            ? array_keys(array_filter($this->estados_membresia, fn($e) => !empty($e) && $e !== 'CAN'))
            : $this->claves_membresia;

        if (count($clavesActivas) < 2) return false;

        $individualesCount = 0;
        foreach ($clavesActivas as $clave) {
            $membresia = Membresias::find($clave);
            if (!$membresia || strpos($membresia->descripcion, 'INDIVIDUAL') === false) return false;
            $individualesCount++;
        }
        return $individualesCount >= 2;
    }

    //Sincroniza claves_membresia basado en estados_membresia, y evalúa si se permite registrar integrantes
    public function comprobarMultiples(): void
    {
        // Flujo edición: claves_membresia se reconstruye desde estados_membresia.
        // Flujo registro nuevo: estados_membresia está vacío, claves_membresia viene del checkbox directamente.
        if (!empty($this->estados_membresia)) {
            $this->claves_membresia = array_keys(array_filter(
                $this->estados_membresia,
                fn($estado) => !empty($estado)
            ));
        }

        if (empty($this->claves_membresia)) {
            $this->registro_permitido = false;
            return;
        }

        // Claves activas: en edición = las que no son CAN; en registro nuevo = todas las seleccionadas
        $clavesActivas = !empty($this->estados_membresia)
            ? array_keys(array_filter($this->estados_membresia, fn($e) => !empty($e) && $e !== 'CAN'))
            : $this->claves_membresia;

        if (empty($clavesActivas)) {
            $this->registro_permitido = false;
            return;
        }

        $individualesCount = 0;
        $todasIndividuales = true;
        foreach ($clavesActivas as $clave) {
            $membresia = Membresias::find($clave);
            if ($membresia && strpos($membresia->descripcion, "INDIVIDUAL") !== false) {
                $individualesCount++;
            } else {
                $todasIndividuales = false;
            }
        }

        // Bloquear solo si TODAS son individuales Y hay menos de 2
        if ($todasIndividuales && $individualesCount < 2) {
            $this->reset('nombre_integrante', 'apellido_p_integrante', 'apellido_m_integrante', 'img_path_integrante', 'fecha_nac', 'parentesco', 'integrantes');
            $this->registro_permitido = false;
        } else {
            $this->registro_permitido = true;
        }
    }
}
