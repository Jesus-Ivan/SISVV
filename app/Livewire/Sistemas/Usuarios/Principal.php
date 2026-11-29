<?php

namespace App\Livewire\Sistemas\Usuarios;

use App\Models\Departamentos;
use App\Models\Rol;
use App\Models\User;
use App\Models\UserPermisos;
use Exception;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class Principal extends Component
{
    use WithPagination;

    public $search = '';
    public $filtro_estado = 'activos'; // 'activos', 'inhabilitados', 'todos'

    // Modales
    public $modalUsuario = false;
    public $modalPermisos = false;
    public $modalInhabilitarUsuario = false;
    public $modalRoles = false;

    // Formulario de Usuario (Crear / Editar)
    public $userId = null;
    public $name = '';
    public $email = '';
    public $password = '';
    public $password_confirmation = '';

    // Formulario de Permisos (Departamentos y Roles)
    public $usuarioSeleccionado = null;
    public $nuevo_departamento = '';
    public $nuevo_rol = '';

    // Formulario de Roles (Catálogo extensible)
    public $rol_clave = '';
    public $rol_descripcion = '';
    public $rol_departamento = 'PV';

    // Confirmar inhabilitación
    public $userInhabilitarId = null;

    public const DEPARTAMENTOS_BASE = [
        'ADM' => 'Administración',
        'ALM' => 'Almacén',
        'COC' => 'Cocina',
        'LOC' => 'Lockers',
        'PORT' => 'Entrada Pórtico (Acceso)',
        'PV' => 'Punto de Venta',
        'RECEP' => 'Recepción',
        'SIS' => 'Sistemas',
    ];

    public const ROLES_BASE = [
        'CAJ' => 'Cajero',
        'MES' => 'Mesero',
    ];

    public function mount()
    {
        $this->garantizarEsquemaBase();
    }

    /**
     * Garantiza columnas y catálogos mínimos si la migración aún no se ejecuta manualmente.
     */
    protected function garantizarEsquemaBase(): void
    {
        if (Schema::hasTable('users')) {
            if (!Schema::hasColumn('users', 'deleted_at')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->softDeletes();
                });
            }
            if (!Schema::hasColumn('users', 'activo')) {
                Schema::table('users', function (Blueprint $table) {
                    $table->boolean('activo')->default(true)->after('email');
                });
            }
        }

        if (Schema::hasTable('roles') && !Schema::hasColumn('roles', 'clave_departamento')) {
            Schema::table('roles', function (Blueprint $table) {
                $table->string('clave_departamento', 50)->nullable()->after('descripcion');
            });
        }

        if (Schema::hasTable('departamentos') && Departamentos::count() === 0) {
            foreach (self::DEPARTAMENTOS_BASE as $clave => $desc) {
                Departamentos::updateOrCreate(['clave' => $clave], ['descripcion' => $desc]);
            }
        }

        if (Schema::hasTable('roles')) {
            foreach (self::ROLES_BASE as $clave => $desc) {
                $rol = Rol::find($clave);
                if (!$rol) {
                    Rol::create([
                        'clave' => $clave,
                        'descripcion' => $desc,
                        'clave_departamento' => 'PV',
                    ]);
                } elseif (empty($rol->clave_departamento)) {
                    $rol->clave_departamento = 'PV';
                    $rol->save();
                }
            }
        }
    }

    public function updatedSearch()
    {
        $this->resetPage();
    }

    public function updatedFiltroEstado()
    {
        $this->resetPage();
    }

    public function updatedNuevoDepartamento()
    {
        $this->nuevo_rol = '';
        $this->resetErrorBag(['nuevo_departamento', 'nuevo_rol']);
    }

    #[Computed()]
    public function departamentos()
    {
        $deptos = Departamentos::orderBy('descripcion', 'asc')->get();
        if ($deptos->isEmpty()) {
            return collect(self::DEPARTAMENTOS_BASE)->map(function ($desc, $clave) {
                return (object) ['clave' => $clave, 'descripcion' => $desc];
            })->values();
        }
        return $deptos;
    }

    #[Computed()]
    public function departamentosMapa()
    {
        return $this->departamentos->pluck('descripcion', 'clave')->toArray();
    }

    #[Computed()]
    public function roles()
    {
        return Rol::orderBy('clave_departamento', 'asc')
            ->orderBy('descripcion', 'asc')
            ->get();
    }

    #[Computed()]
    public function rolesMapa()
    {
        return $this->roles->pluck('descripcion', 'clave')->toArray() + self::ROLES_BASE;
    }

    #[Computed()]
    public function rolesDisponiblesDepartamento()
    {
        if (empty($this->nuevo_departamento)) {
            return collect();
        }

        return Rol::where(function ($q) {
            $q->where('clave_departamento', $this->nuevo_departamento)
                ->orWhereNull('clave_departamento');
        })
            ->orderBy('descripcion', 'asc')
            ->get();
    }

    #[Computed()]
    public function usuarios()
    {
        $query = User::withTrashed()->with(['permisos.rol', 'permisos.departamento']);
        $tieneActivo = Schema::hasColumn('users', 'activo');

        if ($this->filtro_estado === 'activos') {
            $query->whereNull('deleted_at');
            if ($tieneActivo) {
                $query->where('activo', true);
            }
        } elseif ($this->filtro_estado === 'inhabilitados') {
            $query->where(function ($q) use ($tieneActivo) {
                $q->whereNotNull('deleted_at');
                if ($tieneActivo) {
                    $q->orWhere('activo', false);
                }
            });
        }

        return $query
            ->when($this->search, function ($q) {
                $q->where(function ($sub) {
                    $sub->where('name', 'like', '%' . $this->search . '%')
                        ->orWhere('email', 'like', '%' . $this->search . '%');
                });
            })
            ->orderBy('name', 'asc')
            ->paginate(10);
    }

    // --- GESTIÓN DE USUARIOS ---

    public function abrirModalCrearUsuario()
    {
        $this->reset(['userId', 'name', 'email', 'password', 'password_confirmation']);
        $this->resetValidation();
        $this->modalUsuario = true;
    }

    public function abrirModalEditarUsuario($id)
    {
        $user = User::withTrashed()->find($id);
        if (!$user) {
            session()->flash('error', 'Usuario no encontrado.');
            return;
        }

        $this->userId = $user->id;
        $this->name = $user->name;
        $this->email = $user->email;
        $this->password = '';
        $this->password_confirmation = '';

        $this->resetValidation();
        $this->modalUsuario = true;
    }

    public function cerrarModalUsuario()
    {
        $this->modalUsuario = false;
    }

    public function guardarUsuario()
    {
        $isEdit = !empty($this->userId);

        $rules = [
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email' . ($isEdit ? ",{$this->userId}" : ''),
            'password' => $isEdit ? 'nullable|min:6|confirmed' : 'required|min:6|confirmed',
        ];

        $messages = [
            'name.required' => 'El nombre es obligatorio.',
            'email.required' => 'El correo es obligatorio.',
            'email.email' => 'El formato del correo es inválido.',
            'email.unique' => 'Este correo ya está registrado.',
            'password.required' => 'La contraseña es obligatoria.',
            'password.min' => 'La contraseña debe tener al menos 6 caracteres.',
            'password.confirmed' => 'La confirmación de la contraseña no coincide.',
        ];

        $this->validate($rules, $messages);

        try {
            if ($isEdit) {
                $user = User::withTrashed()->findOrFail($this->userId);
                $user->name = $this->name;
                $user->email = $this->email;
                if (!empty($this->password)) {
                    $user->password = Hash::make($this->password);
                }
                $user->save();
                session()->flash('success', "Usuario '{$user->name}' actualizado correctamente.");
            } else {
                $datos = [
                    'name' => $this->name,
                    'email' => $this->email,
                    'password' => Hash::make($this->password),
                ];
                if (Schema::hasColumn('users', 'activo')) {
                    $datos['activo'] = true;
                }
                $user = User::create($datos);
                session()->flash('success', "Usuario '{$user->name}' creado exitosamente.");
            }

            $this->modalUsuario = false;
        } catch (Exception $e) {
            session()->flash('error', 'Error al guardar el usuario: ' . $e->getMessage());
        }
    }

    public function confirmarInhabilitarUsuario($id)
    {
        if (auth()->id() == $id) {
            session()->flash('error', 'No puedes inhabilitar tu propio usuario autenticado.');
            return;
        }

        $this->userInhabilitarId = $id;
        $this->modalInhabilitarUsuario = true;
    }

    public function cerrarModalInhabilitarUsuario()
    {
        $this->modalInhabilitarUsuario = false;
        $this->userInhabilitarId = null;
    }

    public function inhabilitarUsuario()
    {
        if (auth()->id() == $this->userInhabilitarId) {
            session()->flash('error', 'No puedes inhabilitar tu propio usuario autenticado.');
            $this->modalInhabilitarUsuario = false;
            return;
        }

        $user = User::withTrashed()->find($this->userInhabilitarId);
        if (!$user) {
            session()->flash('error', 'Usuario no encontrado.');
            $this->modalInhabilitarUsuario = false;
            return;
        }

        try {
            DB::transaction(function () use ($user) {
                if (Schema::hasColumn('users', 'activo')) {
                    $user->activo = false;
                    $user->save();
                } else {
                    $user->delete();
                }

                // Revocar tokens Sanctum activos para bloquear acceso móvil inmediato
                $user->tokens()->delete();
            });

            session()->flash('success', "Usuario '{$user->name}' inhabilitado. Ya no podrá iniciar sesión.");
            $this->modalInhabilitarUsuario = false;
            $this->userInhabilitarId = null;
        } catch (Exception $e) {
            session()->flash('error', 'Error al inhabilitar usuario: ' . $e->getMessage());
            $this->modalInhabilitarUsuario = false;
        }
    }

    public function habilitarUsuario($id)
    {
        try {
            $user = User::withTrashed()->find($id);
            if ($user) {
                if ($user->trashed()) {
                    $user->restore();
                }
                if (Schema::hasColumn('users', 'activo')) {
                    $user->activo = true;
                    $user->save();
                }
                session()->flash('success', "Usuario '{$user->name}' habilitado exitosamente.");
            }
        } catch (Exception $e) {
            session()->flash('error', 'Error al habilitar usuario: ' . $e->getMessage());
        }
    }

    // --- GESTIÓN DE PERMISOS (DEPARTAMENTOS Y ROLES) ---

    public function abrirModalPermisos($id)
    {
        $user = User::withTrashed()->with(['permisos.rol', 'permisos.departamento'])->find($id);
        if (!$user) {
            session()->flash('error', 'Usuario no encontrado.');
            return;
        }

        $this->usuarioSeleccionado = $user;
        $this->reset(['nuevo_departamento', 'nuevo_rol']);
        $this->resetValidation();
        $this->modalPermisos = true;
    }

    public function cerrarModalPermisos()
    {
        $this->modalPermisos = false;
        $this->usuarioSeleccionado = null;
    }

    public function agregarPermiso()
    {
        $clavesDeptos = array_keys($this->departamentosMapa);
        $rolesDisponibles = $this->rolesDisponiblesDepartamento->pluck('clave')->toArray();

        $rules = [
            'nuevo_departamento' => 'required|string|in:' . implode(',', $clavesDeptos),
            'nuevo_rol' => $this->nuevo_departamento === 'PV'
                ? 'required|string|in:' . implode(',', $rolesDisponibles)
                : 'nullable|string' . (!empty($rolesDisponibles) ? '|in:' . implode(',', $rolesDisponibles) : ''),
        ];

        $messages = [
            'nuevo_departamento.required' => 'Selecciona un departamento.',
            'nuevo_rol.required' => 'Para Punto de Venta es obligatorio seleccionar un rol (ej. Cajero o Mesero).',
            'nuevo_rol.in' => 'El rol seleccionado no es válido para este departamento.',
        ];

        $this->validate($rules, $messages);

        $rolClave = !empty($this->nuevo_rol) ? $this->nuevo_rol : null;

        $existe = UserPermisos::where('id_user', $this->usuarioSeleccionado->id)
            ->where('clave_departamento', $this->nuevo_departamento)
            ->when($rolClave, function ($q) use ($rolClave) {
                $q->where('clave_rol', $rolClave);
            }, function ($q) {
                $q->whereNull('clave_rol');
            })
            ->exists();

        if ($existe) {
            $this->addError('nuevo_departamento', 'El usuario ya tiene asignado este departamento/rol.');
            return;
        }

        try {
            UserPermisos::create([
                'id_user' => $this->usuarioSeleccionado->id,
                'clave_departamento' => $this->nuevo_departamento,
                'clave_rol' => $rolClave,
            ]);

            $this->usuarioSeleccionado->load(['permisos.rol', 'permisos.departamento']);
            $this->reset(['nuevo_departamento', 'nuevo_rol']);
            session()->flash('success', 'Departamento asignado correctamente.');
        } catch (Exception $e) {
            session()->flash('error', 'Error al asignar departamento: ' . $e->getMessage());
        }
    }

    public function eliminarPermiso($permisoId)
    {
        try {
            $permiso = UserPermisos::find($permisoId);
            if ($permiso && $permiso->id_user == $this->usuarioSeleccionado->id) {
                $permiso->delete();
                $this->usuarioSeleccionado->load(['permisos.rol', 'permisos.departamento']);
                session()->flash('success', 'Permiso revocado correctamente.');
            }
        } catch (Exception $e) {
            session()->flash('error', 'Error al revocar permiso: ' . $e->getMessage());
        }
    }

    // --- CATÁLOGO DE ROLES EXTENSIBLE ---

    public function abrirModalRoles()
    {
        $this->reset(['rol_clave', 'rol_descripcion']);
        $this->rol_departamento = 'PV';
        $this->resetValidation();
        $this->modalRoles = true;
    }

    public function cerrarModalRoles()
    {
        $this->modalRoles = false;
    }

    public function guardarRol()
    {
        $this->rol_clave = strtoupper(trim($this->rol_clave));
        $clavesDeptos = array_keys($this->departamentosMapa);

        $this->validate([
            'rol_clave' => 'required|string|max:50|alpha_dash|unique:roles,clave',
            'rol_descripcion' => 'required|string|max:80',
            'rol_departamento' => 'nullable|string|in:' . implode(',', $clavesDeptos),
        ], [
            'rol_clave.required' => 'La clave del rol es obligatoria.',
            'rol_clave.alpha_dash' => 'La clave solo debe contener letras, números, guiones o guion bajo.',
            'rol_clave.unique' => 'Ya existe un rol con esa clave.',
            'rol_descripcion.required' => 'La descripción del rol es obligatoria.',
        ]);

        try {
            Rol::create([
                'clave' => $this->rol_clave,
                'descripcion' => trim($this->rol_descripcion),
                'clave_departamento' => !empty($this->rol_departamento) ? $this->rol_departamento : null,
            ]);

            $this->reset(['rol_clave', 'rol_descripcion']);
            $this->rol_departamento = 'PV';
            session()->flash('success', 'Rol registrado correctamente en el catálogo.');
        } catch (Exception $e) {
            session()->flash('error', 'Error al registrar rol: ' . $e->getMessage());
        }
    }

    public function eliminarRol($clave)
    {
        if (in_array($clave, ['CAJ', 'MES'], true)) {
            session()->flash('error', 'Los roles base Cajero (CAJ) y Mesero (MES) no pueden eliminarse.');
            return;
        }

        if (UserPermisos::where('clave_rol', $clave)->exists()) {
            session()->flash('error', 'No se puede eliminar este rol porque está asignado a uno o más usuarios.');
            return;
        }

        try {
            Rol::where('clave', $clave)->delete();
            session()->flash('success', "Rol '{$clave}' eliminado del catálogo.");
        } catch (Exception $e) {
            session()->flash('error', 'Error al eliminar rol: ' . $e->getMessage());
        }
    }

    public function render()
    {
        return view('livewire.sistemas.usuarios.principal');
    }
}
