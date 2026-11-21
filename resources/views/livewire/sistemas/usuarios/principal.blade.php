<div class="m-4">
    {{-- VENTANA FLOTANTE DE ALERTAS (PARTE INFERIOR IZQUIERDA) --}}
    <div class="fixed bottom-4 left-4 z-[9999] flex flex-col gap-2 max-w-md w-full pointer-events-none"
        style="z-index: 99999;">
        @if (session()->has('success'))
            <div x-data="{ show: true }" x-show="show" x-init="setTimeout(() => show = false, 6000)"
                x-transition:enter="transition ease-out duration-300" x-transition:enter-start="opacity-0 translate-y-4"
                x-transition:enter-end="opacity-100 translate-y-0" x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0" x-transition:leave-end="opacity-0 translate-y-4"
                class="pointer-events-auto flex items-center p-4 text-green-900 rounded-lg bg-green-50 border-2 border-green-300 shadow-2xl dark:bg-gray-800 dark:text-green-300 dark:border-green-700"
                role="alert">
                <svg class="flex-shrink-0 w-5 h-5 text-green-600 dark:text-green-400 me-2" fill="currentColor"
                    viewBox="0 0 20 20">
                    <path fill-rule="evenodd"
                        d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z"
                        clip-rule="evenodd"></path>
                </svg>
                <div class="text-sm font-semibold flex-1">
                    {{ session('success') }}
                </div>
                <button type="button" @click="show = false"
                    class="ms-2 -mx-1.5 -my-1.5 bg-green-50 text-green-600 rounded-lg p-1.5 hover:bg-green-200 inline-flex items-center justify-center h-8 w-8 dark:bg-gray-800 dark:text-green-400 dark:hover:bg-gray-700">
                    <span class="sr-only">Cerrar</span>
                    <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                </button>
            </div>
        @endif

        @if (session()->has('error'))
            <div x-data="{ show: true }" x-show="show" x-transition:enter="transition ease-out duration-300"
                x-transition:enter-start="opacity-0 translate-y-4" x-transition:enter-end="opacity-100 translate-y-0"
                x-transition:leave="transition ease-in duration-200"
                x-transition:leave-start="opacity-100 translate-y-0" x-transition:leave-end="opacity-0 translate-y-4"
                class="pointer-events-auto flex items-center p-4 text-red-900 rounded-lg bg-red-50 border-2 border-red-300 shadow-2xl dark:bg-gray-800 dark:text-red-300 dark:border-red-700"
                role="alert">
                <svg class="flex-shrink-0 w-5 h-5 text-red-600 dark:text-red-400 me-2" fill="currentColor"
                    viewBox="0 0 20 20">
                    <path fill-rule="evenodd"
                        d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7 4a1 1 0 11-2 0 1 1 0 012 0zm-1-9a1 1 0 00-1 1v4a1 1 0 102 0V6a1 1 0 00-1-1z"
                        clip-rule="evenodd"></path>
                </svg>
                <div class="text-sm font-semibold flex-1">
                    {{ session('error') }}
                </div>
                <button type="button" @click="show = false"
                    class="ms-2 -mx-1.5 -my-1.5 bg-red-50 text-red-600 rounded-lg p-1.5 hover:bg-red-200 inline-flex items-center justify-center h-8 w-8 dark:bg-gray-800 dark:text-red-400 dark:hover:bg-gray-700">
                    <span class="sr-only">Cerrar</span>
                    <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                </button>
            </div>
        @endif
    </div>

    {{-- Encabezado, filtros, buscador y botones --}}
    <div class="flex flex-col md:flex-row justify-between items-center gap-4 mb-4">
        <div class="flex flex-col sm:flex-row items-center gap-3 w-full md:w-2/3">
            {{-- Buscador --}}
            <div class="relative w-full sm:w-80">
                <div class="absolute inset-y-0 left-0 flex items-center pl-3 pointer-events-none">
                    <svg class="w-4 h-4 text-gray-500 dark:text-gray-400" aria-hidden="true"
                        xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 20">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="m19 19-4-4m0-7A7 7 0 1 1 1 8a7 7 0 0 1 14 0Z" />
                    </svg>
                </div>
                <input type="text" id="search-usuarios" wire:model.live.debounce.300ms="search"
                    class="block w-full p-2.5 pl-10 text-sm text-gray-900 border border-gray-300 rounded-lg bg-gray-50 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white"
                    placeholder="Buscar por nombre o correo...">
            </div>

            {{-- Filtro de estado --}}
            <div class="inline-flex rounded-md shadow-sm w-full sm:w-auto" role="group">
                <button type="button" wire:click="$set('filtro_estado', 'activos')"
                    class="px-3 py-2 text-xs font-medium border rounded-s-lg {{ $filtro_estado === 'activos' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Activos
                </button>
                <button type="button" wire:click="$set('filtro_estado', 'inhabilitados')"
                    class="px-3 py-2 text-xs font-medium border-t border-b {{ $filtro_estado === 'inhabilitados' ? 'bg-red-600 text-white border-red-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Inhabilitados
                </button>
                <button type="button" wire:click="$set('filtro_estado', 'todos')"
                    class="px-3 py-2 text-xs font-medium border rounded-e-lg {{ $filtro_estado === 'todos' ? 'bg-gray-800 text-white border-gray-800' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Todos
                </button>
            </div>
        </div>

        <div class="flex items-center gap-2 w-full md:w-auto justify-end">
            <button type="button" wire:click="abrirModalRoles"
                class="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-medium text-gray-800 bg-gray-100 border border-gray-300 rounded-lg hover:bg-gray-200 dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600 dark:hover:bg-gray-600">
                <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                    <path stroke-linecap="round" stroke-linejoin="round" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4" />
                </svg>
                Catálogo de Roles
            </button>

            <button type="button" wire:click="abrirModalCrearUsuario"
                class="inline-flex items-center gap-1.5 px-4 py-2 text-xs font-medium text-white bg-blue-700 rounded-lg hover:bg-blue-800 focus:ring-4 focus:outline-none focus:ring-blue-300 dark:bg-blue-600 dark:hover:bg-blue-700">
                <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                    fill="currentColor" viewBox="0 0 24 24">
                    <path fill-rule="evenodd"
                        d="M9 4a4 4 0 1 0 0 8 4 4 0 0 0 0-8Zm-2 9a4 4 0 0 0-4 4v1a2 2 0 0 0 2 2h8a2 2 0 0 0 2-2v-1a4 4 0 0 0-4-4H7Zm8-1a1 1 0 0 1 1-1h1v-1a1 1 0 1 1 2 0v1h1a1 1 0 1 1 0 2h-1v1a1 1 0 1 1-2 0v-1h-1a1 1 0 0 1-1-1Z"
                        clip-rule="evenodd" />
                </svg>
                Nuevo Usuario
            </button>
        </div>
    </div>

    {{-- Tabla de Usuarios --}}
    <div class="relative overflow-x-auto shadow-md sm:rounded-lg">
        <table class="w-full text-sm text-left rtl:text-right text-gray-500 dark:text-gray-400">
            <thead class="text-xs text-gray-700 uppercase bg-gray-50 dark:bg-gray-700 dark:text-gray-400">
                <tr>
                    <th scope="col" class="px-6 py-3">Usuario</th>
                    <th scope="col" class="px-6 py-3">Correo</th>
                    <th scope="col" class="px-6 py-3">Estado</th>
                    <th scope="col" class="px-6 py-3">Departamentos y Roles</th>
                    <th scope="col" class="px-6 py-3 text-right">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->usuarios as $u)
                    @php
                        $estaInhabilitado = !$u->estaActivo();
                    @endphp
                    <tr
                        class="odd:bg-white odd:dark:bg-gray-900 even:bg-gray-50 even:dark:bg-gray-800 border-b dark:border-gray-700 {{ $estaInhabilitado ? 'opacity-70 bg-red-50/50 dark:bg-red-950/20' : '' }}">
                        <td class="px-6 py-4 font-bold text-gray-900 dark:text-white">
                            <div class="flex items-center gap-2">
                                <span>{{ $u->name }}</span>
                                @if (auth()->id() == $u->id)
                                    <span
                                        class="text-[11px] bg-blue-100 text-blue-800 px-2 py-0.5 rounded font-normal dark:bg-blue-900 dark:text-blue-200">
                                        Tú
                                    </span>
                                @endif
                            </div>
                        </td>
                        <td class="px-6 py-4 text-gray-600 dark:text-gray-300">
                            {{ $u->email }}
                        </td>
                        <td class="px-6 py-4">
                            @if ($estaInhabilitado)
                                <span
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-red-100 text-red-800 dark:bg-red-900 dark:text-red-300">
                                    Inhabilitado
                                </span>
                            @else
                                <span
                                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-300">
                                    Activo
                                </span>
                            @endif
                        </td>
                        <td class="px-6 py-4">
                            @if ($u->permisos->isEmpty())
                                <span class="text-xs text-gray-400 italic">Sin departamentos asignados</span>
                            @else
                                <div class="flex flex-wrap items-center gap-1.5">
                                    @foreach ($u->permisos as $p)
                                        @php
                                            $esPv = $p->clave_departamento === 'PV';
                                            $esSis = $p->clave_departamento === 'SIS';
                                            $nombreDepto = $this->departamentosMapa[$p->clave_departamento] ?? $p->clave_departamento;
                                            $nombreRol = $p->clave_rol ? ($this->rolesMapa[$p->clave_rol] ?? $p->clave_rol) : null;
                                        @endphp
                                        <span
                                            class="inline-flex items-center text-xs font-medium px-2.5 py-0.5 rounded border {{ $esSis ? 'bg-purple-50 text-purple-800 border-purple-200 dark:bg-purple-900/40 dark:text-purple-200 dark:border-purple-700' : ($esPv ? 'bg-amber-50 text-amber-800 border-amber-200 dark:bg-amber-900/30 dark:text-amber-300 dark:border-amber-700' : 'bg-blue-50 text-blue-700 border-blue-200 dark:bg-blue-900/40 dark:text-blue-300 dark:border-blue-800') }}">
                                            {{ $nombreDepto }}
                                            @if ($esPv)
                                                <span class="ms-1 text-[10px] opacity-75">(Todas las zonas)</span>
                                            @endif
                                            @if ($nombreRol)
                                                <span
                                                    class="ms-1.5 px-1.5 py-0.2 rounded text-[10px] font-bold {{ $p->clave_rol === 'CAJ' ? 'bg-purple-100 text-purple-800 dark:bg-purple-800 dark:text-purple-100' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-800 dark:text-emerald-100' }}">
                                                    {{ $nombreRol }}
                                                </span>
                                            @endif
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-right space-x-2 whitespace-nowrap">
                            @if (!$estaInhabilitado)
                                <button type="button" wire:click="abrirModalPermisos({{ $u->id }})"
                                    class="inline-flex items-center text-xs font-semibold px-2.5 py-1 text-white bg-indigo-600 hover:bg-indigo-700 rounded shadow-sm">
                                    Permisos ({{ $u->permisos->count() }})
                                </button>
                                <button type="button" wire:click="abrirModalEditarUsuario({{ $u->id }})"
                                    class="font-medium text-blue-600 dark:text-blue-500 hover:underline text-xs">
                                    Editar
                                </button>
                                @if (auth()->id() != $u->id)
                                    <button type="button" wire:click="confirmarInhabilitarUsuario({{ $u->id }})"
                                        class="font-medium text-red-600 dark:text-red-500 hover:underline text-xs">
                                        Inhabilitar
                                    </button>
                                @endif
                            @else
                                <button type="button" wire:click="habilitarUsuario({{ $u->id }})"
                                    class="inline-flex items-center text-xs font-semibold px-2.5 py-1 text-white bg-green-600 hover:bg-green-700 rounded shadow-sm">
                                    Habilitar Usuario
                                </button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">
                            No se encontraron usuarios con el filtro seleccionado.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $this->usuarios->links() }}
    </div>

    {{-- MODAL GESTIONAR PERMISOS (DEPARTAMENTOS Y ROLES) --}}
    @if ($modalPermisos && $usuarioSeleccionado)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-2xl max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800">
                    {{-- Header modal --}}
                    <div class="flex items-center justify-between p-4 md:p-5 border-b rounded-t dark:border-gray-600">
                        <div>
                            <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                                Departamentos y Permisos: {{ $usuarioSeleccionado->name }}
                            </h3>
                            <p class="text-xs text-gray-500">{{ $usuarioSeleccionado->email }}</p>
                        </div>
                        <button type="button" wire:click="cerrarModalPermisos"
                            class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ms-auto inline-flex justify-center items-center dark:hover:bg-gray-600 dark:hover:text-white">
                            <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                fill="none" viewBox="0 0 14 14">
                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                    stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                            </svg>
                        </button>
                    </div>

                    <div class="p-4 md:p-5 space-y-4">
                        {{-- Lista de Departamentos Asignados --}}
                        <div>
                            <h4 class="text-xs font-bold uppercase text-gray-500 dark:text-gray-400 mb-2">
                                Departamentos Asignados ({{ $usuarioSeleccionado->permisos->count() }})
                            </h4>
                            <div
                                class="border rounded-lg border-gray-200 dark:border-gray-600 divide-y dark:divide-gray-700 bg-gray-50 dark:bg-gray-900/30">
                                @forelse ($usuarioSeleccionado->permisos as $perm)
                                    @php
                                        $esPv = $perm->clave_departamento === 'PV';
                                        $esSis = $perm->clave_departamento === 'SIS';
                                        $nomDepto = $this->departamentosMapa[$perm->clave_departamento] ?? $perm->clave_departamento;
                                        $nomRol = $perm->clave_rol ? ($this->rolesMapa[$perm->clave_rol] ?? $perm->clave_rol) : null;
                                    @endphp
                                    <div class="flex items-center justify-between px-3 py-2.5 text-xs">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="font-bold text-gray-900 dark:text-white">
                                                {{ $nomDepto }}
                                            </span>
                                            <span class="text-gray-400 font-mono">({{ $perm->clave_departamento }})</span>
                                            @if ($esSis)
                                                <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-purple-100 text-purple-800 dark:bg-purple-900 dark:text-purple-200">
                                                    Superadmin: Acceso total a todos los departamentos
                                                </span>
                                            @elseif ($esPv)
                                                <span class="px-2 py-0.5 rounded text-[10px] font-semibold bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-200">
                                                    Acceso a todos los Puntos de Venta
                                                </span>
                                            @endif
                                            @if ($nomRol)
                                                <span
                                                    class="px-2 py-0.5 rounded text-[11px] font-bold {{ $perm->clave_rol === 'CAJ' ? 'bg-purple-100 text-purple-800 dark:bg-purple-800 dark:text-purple-100' : 'bg-emerald-100 text-emerald-800 dark:bg-emerald-800 dark:text-emerald-100' }}">
                                                    Rol: {{ $nomRol }} ({{ $perm->clave_rol }})
                                                </span>
                                            @endif
                                        </div>
                                        <button type="button" wire:click="eliminarPermiso({{ $perm->id }})"
                                            class="text-red-600 hover:text-red-800 font-semibold hover:underline ms-2">
                                            Revocar
                                        </button>
                                    </div>
                                @empty
                                    <div class="px-3 py-3 text-xs text-gray-400 italic">
                                        Sin departamentos asignados.
                                    </div>
                                @endforelse
                            </div>
                        </div>

                        {{-- Formulario para Asignar Nuevo Departamento --}}
                        <div class="border-t pt-4 dark:border-gray-600">
                            <h4 class="text-sm font-semibold uppercase text-gray-700 dark:text-gray-300 mb-3">
                                + Asignar Departamento
                            </h4>

                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                                {{-- Departamento --}}
                                <div>
                                    <label class="block mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Departamento <span class="text-red-500">*</span>
                                    </label>
                                    <select wire:model.live="nuevo_departamento"
                                        class="bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                        <option value="">Selecciona departamento...</option>
                                        @foreach ($this->departamentos as $depto)
                                            <option value="{{ $depto->clave }}">
                                                {{ $depto->descripcion }} ({{ $depto->clave }})
                                            </option>
                                        @endforeach
                                    </select>
                                    @error('nuevo_departamento')
                                        <span class="text-xs text-red-500 font-semibold">{{ $message }}</span>
                                    @enderror
                                </div>

                                {{-- Rol (si hay roles configurados para el departamento seleccionado) --}}
                                @if ($this->rolesDisponiblesDepartamento->isNotEmpty())
                                    <div>
                                        <label class="block mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                            Rol en el departamento
                                            @if ($nuevo_departamento === 'PV')
                                                <span class="text-red-500">*</span>
                                            @else
                                                <span class="text-gray-400">(opcional)</span>
                                            @endif
                                        </label>
                                        <select wire:model="nuevo_rol"
                                            class="bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                            <option value="">Selecciona rol...</option>
                                            @foreach ($this->rolesDisponiblesDepartamento as $rol)
                                                <option value="{{ $rol->clave }}">
                                                    {{ $rol->descripcion }} ({{ $rol->clave }})
                                                </option>
                                            @endforeach
                                        </select>
                                        @error('nuevo_rol')
                                            <span class="text-xs text-red-500 font-semibold">{{ $message }}</span>
                                        @enderror
                                    </div>
                                @endif
                            </div>

                            @if ($nuevo_departamento === 'PV')
                                <p class="mt-2 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded p-2 dark:bg-amber-900/20 dark:text-amber-300 dark:border-amber-800">
                                    Al asignar <strong>Punto de Venta (PV)</strong>, el usuario tendrá acceso automático a todos los puntos de venta y nuevas zonas activas del sistema según su rol.
                                </p>
                            @elseif ($nuevo_departamento === 'SIS')
                                <p class="mt-2 text-xs text-purple-700 bg-purple-50 border border-purple-200 rounded p-2 dark:bg-purple-900/20 dark:text-purple-300 dark:border-purple-800">
                                    El departamento <strong>Sistemas (SIS)</strong> otorga acceso superadmin a todos los departamentos del sistema.
                                </p>
                            @endif

                            <div class="mt-3 flex justify-end">
                                <button type="button" wire:click="agregarPermiso"
                                    class="text-white bg-green-600 hover:bg-green-700 font-medium rounded-lg text-xs px-4 py-2">
                                    + Asignar Departamento
                                </button>
                            </div>
                        </div>
                    </div>

                    {{-- Footer modal --}}
                    <div class="flex items-center justify-end p-4 border-t dark:border-gray-600">
                        <button type="button" wire:click="cerrarModalPermisos"
                            class="text-gray-500 bg-white hover:bg-gray-100 rounded-lg border border-gray-200 text-xs font-medium px-4 py-2 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500">
                            Cerrar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- MODAL CATÁLOGO DE ROLES --}}
    @if ($modalRoles)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-xl max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800">
                    <div class="flex items-center justify-between p-4 md:p-5 border-b rounded-t dark:border-gray-600">
                        <div>
                            <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                                Catálogo de Roles del Sistema
                            </h3>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Administra los roles actuales (Cajero, Mesero) o agrega nuevos roles por departamento.
                            </p>
                        </div>
                        <button type="button" wire:click="cerrarModalRoles"
                            class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ms-auto inline-flex justify-center items-center dark:hover:bg-gray-600 dark:hover:text-white">
                            <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                fill="none" viewBox="0 0 14 14">
                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                    stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                            </svg>
                        </button>
                    </div>

                    <div class="p-4 md:p-5 space-y-4">
                        {{-- Roles Existentes --}}
                        <div class="border rounded-lg border-gray-200 dark:border-gray-600 overflow-hidden">
                            <table class="w-full text-xs text-left text-gray-600 dark:text-gray-300">
                                <thead class="bg-gray-50 dark:bg-gray-700 text-gray-700 dark:text-gray-200 uppercase">
                                    <tr>
                                        <th class="px-3 py-2">Clave</th>
                                        <th class="px-3 py-2">Descripción</th>
                                        <th class="px-3 py-2">Departamento</th>
                                        <th class="px-3 py-2 text-right">Acción</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y dark:divide-gray-700">
                                    @foreach ($this->roles as $rol)
                                        <tr>
                                            <td class="px-3 py-2 font-mono font-bold text-gray-900 dark:text-white">
                                                {{ $rol->clave }}
                                            </td>
                                            <td class="px-3 py-2">
                                                {{ $rol->descripcion }}
                                            </td>
                                            <td class="px-3 py-2">
                                                @if ($rol->clave_departamento)
                                                    <span class="px-2 py-0.5 rounded bg-blue-50 text-blue-700 dark:bg-blue-900/40 dark:text-blue-300">
                                                        {{ $this->departamentosMapa[$rol->clave_departamento] ?? $rol->clave_departamento }}
                                                    </span>
                                                @else
                                                    <span class="px-2 py-0.5 rounded bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                                                        General
                                                    </span>
                                                @endif
                                            </td>
                                            <td class="px-3 py-2 text-right">
                                                @if (in_array($rol->clave, ['CAJ', 'MES']))
                                                    <span class="text-[11px] text-gray-400 italic">Base</span>
                                                @else
                                                    <button type="button" wire:click="eliminarRol('{{ $rol->clave }}')"
                                                        class="text-red-600 hover:underline font-semibold">
                                                        Eliminar
                                                    </button>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>

                        {{-- Agregar Nuevo Rol --}}
                        <form wire:submit="guardarRol" class="border-t pt-4 dark:border-gray-600 space-y-3">
                            <h4 class="text-sm font-semibold uppercase text-gray-700 dark:text-gray-300">
                                + Agregar Nuevo Rol
                            </h4>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                                <div>
                                    <label class="block mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Clave <span class="text-red-500">*</span>
                                    </label>
                                    <input type="text" wire:model="rol_clave" placeholder="Ej. CAP" maxlength="50"
                                        class="bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-lg block w-full p-2 uppercase dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                    @error('rol_clave')
                                        <span class="text-xs text-red-500">{{ $message }}</span>
                                    @enderror
                                </div>
                                <div>
                                    <label class="block mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Descripción <span class="text-red-500">*</span>
                                    </label>
                                    <input type="text" wire:model="rol_descripcion" placeholder="Ej. Capitán de Meseros" maxlength="80"
                                        class="bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-lg block w-full p-2 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                    @error('rol_descripcion')
                                        <span class="text-xs text-red-500">{{ $message }}</span>
                                    @enderror
                                </div>
                                <div>
                                    <label class="block mb-1 text-xs font-medium text-gray-700 dark:text-gray-300">
                                        Departamento
                                    </label>
                                    <select wire:model="rol_departamento"
                                        class="bg-gray-50 border border-gray-300 text-gray-900 text-xs rounded-lg block w-full p-2 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                        <option value="">General (Cualquier dpto)</option>
                                        @foreach ($this->departamentos as $depto)
                                            <option value="{{ $depto->clave }}">{{ $depto->descripcion }}</option>
                                        @endforeach
                                    </select>
                                    @error('rol_departamento')
                                        <span class="text-xs text-red-500">{{ $message }}</span>
                                    @enderror
                                </div>
                            </div>
                            <div class="flex justify-end">
                                <button type="submit"
                                    class="text-white bg-blue-700 hover:bg-blue-800 font-medium rounded-lg text-xs px-4 py-2">
                                    Registrar Rol
                                </button>
                            </div>
                        </form>
                    </div>

                    <div class="flex items-center justify-end p-4 border-t dark:border-gray-600">
                        <button type="button" wire:click="cerrarModalRoles"
                            class="text-gray-500 bg-white hover:bg-gray-100 rounded-lg border border-gray-200 text-xs font-medium px-4 py-2 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500">
                            Cerrar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif

    {{-- MODAL CREAR / EDITAR USUARIO --}}
    @if ($modalUsuario)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-md max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800">
                    <div class="flex items-center justify-between p-4 md:p-5 border-b rounded-t dark:border-gray-600">
                        <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                            {{ $userId ? 'Editar Usuario' : 'Nuevo Usuario' }}
                        </h3>
                        <button type="button" wire:click="cerrarModalUsuario"
                            class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ms-auto inline-flex justify-center items-center dark:hover:bg-gray-600 dark:hover:text-white">
                            <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                fill="none" viewBox="0 0 14 14">
                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                    stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                            </svg>
                        </button>
                    </div>

                    <form wire:submit="guardarUsuario" class="p-4 md:p-5 space-y-4">
                        <div>
                            <label class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Nombre Completo <span class="text-red-500">*</span>
                            </label>
                            <input type="text" wire:model="name"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white"
                                placeholder="Ej. Juan Pérez">
                            @error('name')
                                <span class="text-xs text-red-500">{{ $message }}</span>
                            @enderror
                        </div>

                        <div>
                            <label class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Correo Electrónico <span class="text-red-500">*</span>
                            </label>
                            <input type="email" wire:model="email"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white"
                                placeholder="usuario@vistaverde.com">
                            @error('email')
                                <span class="text-xs text-red-500">{{ $message }}</span>
                            @enderror
                        </div>

                        <div>
                            <label class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                {{ $userId ? 'Nueva Contraseña (opcional)' : 'Contraseña Temporal' }}
                                @if (!$userId)
                                    <span class="text-red-500">*</span>
                                @endif
                            </label>
                            <input type="password" wire:model="password"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white"
                                placeholder="Mínimo 6 caracteres">
                            @error('password')
                                <span class="text-xs text-red-500">{{ $message }}</span>
                            @enderror
                        </div>

                        <div>
                            <label class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Confirmar Contraseña
                                @if (!$userId)
                                    <span class="text-red-500">*</span>
                                @endif
                            </label>
                            <input type="password" wire:model="password_confirmation"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white"
                                placeholder="Repetir contraseña">
                        </div>

                        <div class="flex items-center justify-end pt-4 border-t dark:border-gray-600 space-x-2">
                            <button type="button" wire:click="cerrarModalUsuario"
                                class="text-gray-500 bg-white hover:bg-gray-100 rounded-lg border border-gray-200 text-sm font-medium px-5 py-2.5 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500">
                                Cancelar
                            </button>
                            <button type="submit"
                                class="text-white bg-blue-700 hover:bg-blue-800 font-medium rounded-lg text-sm px-5 py-2.5">
                                {{ $userId ? 'Guardar Cambios' : 'Crear Usuario' }}
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    {{-- MODAL CONFIRMAR INHABILITACIÓN --}}
    @if ($modalInhabilitarUsuario)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-md max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800 p-6 text-center">
                    <svg class="mx-auto mb-4 text-red-500 w-12 h-12" aria-hidden="true"
                        xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 20">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="M10 11V6m0 8h.01M19 10a9 9 0 1 1-18 0 9 9 0 0 1 18 0Z" />
                    </svg>
                    <h3 class="mb-2 text-lg font-bold text-gray-800 dark:text-white">
                        ¿Inhabilitar a este usuario?
                    </h3>
                    <p class="mb-5 text-sm text-gray-500 dark:text-gray-400">
                        El usuario no podrá iniciar sesión en el sistema web ni en la aplicación móvil hasta que sea habilitado nuevamente. Su historial de operaciones se conservará intacto.
                    </p>
                    <div class="flex justify-center gap-3">
                        <button type="button" wire:click="cerrarModalInhabilitarUsuario"
                            class="py-2.5 px-5 text-sm font-medium text-gray-700 bg-white rounded-lg border border-gray-300 hover:bg-gray-100 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500">
                            Cancelar
                        </button>
                        <button type="button" wire:click="inhabilitarUsuario"
                            class="text-white bg-red-600 hover:bg-red-800 font-medium rounded-lg text-sm inline-flex items-center px-5 py-2.5">
                            Sí, Inhabilitar
                        </button>
                    </div>
                </div>
            </div>
        </div>
    @endif
</div>
