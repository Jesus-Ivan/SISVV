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

    {{-- Encabezado, filtros y buscador --}}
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
                <input type="text" id="search-puntos" wire:model.live.debounce.300ms="search"
                    class="block w-full p-2.5 pl-10 text-sm text-gray-900 border border-gray-300 rounded-lg bg-gray-50 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white"
                    placeholder="Buscar clave o nombre...">
            </div>

            {{-- Filtro de estado --}}
            <div class="inline-flex rounded-md shadow-sm w-full sm:w-auto" role="group">
                <button type="button" wire:click="$set('filtro_estado', 'todos')"
                    class="px-3 py-2 text-xs font-medium border rounded-s-lg {{ $filtro_estado === 'todos' ? 'bg-blue-600 text-white border-blue-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Todos
                </button>
                <button type="button" wire:click="$set('filtro_estado', 'activos')"
                    class="px-3 py-2 text-xs font-medium border-t border-b {{ $filtro_estado === 'activos' ? 'bg-green-600 text-white border-green-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Visibles
                </button>
                <button type="button" wire:click="$set('filtro_estado', 'ocultos')"
                    class="px-3 py-2 text-xs font-medium border rounded-e-lg {{ $filtro_estado === 'ocultos' ? 'bg-amber-600 text-white border-amber-600' : 'bg-white text-gray-700 border-gray-300 hover:bg-gray-50 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-600' }}">
                    Ocultos
                </button>
            </div>
        </div>

        <button type="button" wire:click="abrirModalCrear"
            class="inline-flex items-center px-4 py-2 text-sm font-medium text-white bg-blue-700 rounded-lg hover:bg-blue-800 focus:ring-4 focus:outline-none focus:ring-blue-300 dark:bg-blue-600 dark:hover:bg-blue-700">
            <svg class="w-5 h-5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                width="24" height="24" fill="currentColor" viewBox="0 0 24 24">
                <path fill-rule="evenodd"
                    d="M4.857 3A1.857 1.857 0 0 0 3 4.857v4.286C3 10.169 3.831 11 4.857 11h4.286A1.857 1.857 0 0 0 11 9.143V4.857A1.857 1.857 0 0 0 9.143 3H4.857Zm10 0A1.857 1.857 0 0 0 13 4.857v4.286c0 1.026.831 1.857 1.857 1.857h4.286A1.857 1.857 0 0 0 21 9.143V4.857A1.857 1.857 0 0 0 19.143 3h-4.286Zm-10 10A1.857 1.857 0 0 0 3 14.857v4.286C3 20.169 3.831 21 4.857 21h4.286A1.857 1.857 0 0 0 11 19.143v-4.286A1.857 1.857 0 0 0 9.143 13H4.857ZM18 14a1 1 0 1 0-2 0v2h-2a1 1 0 1 0 0 2h2v2a1 1 0 1 0 2 0v-2h2a1 1 0 1 0 0-2h-2v-2Z"
                    clip-rule="evenodd" />
            </svg>
        </button>
    </div>

    {{-- Tabla de Puntos de Venta --}}
    <div class="relative overflow-x-auto shadow-md sm:rounded-lg">
        <table class="w-full text-sm text-left rtl:text-right text-gray-500 dark:text-gray-400">
            <thead class="text-xs text-gray-700 uppercase bg-gray-50 dark:bg-gray-700 dark:text-gray-400">
                <tr>
                    <th scope="col" class="px-6 py-3">Clave</th>
                    <th scope="col" class="px-6 py-3">Nombre</th>
                    <th scope="col" class="px-6 py-3">Bodega Almacén</th>
                    <th scope="col" class="px-6 py-3 text-center">Inventariable</th>
                    <th scope="col" class="px-6 py-3 text-center">Estado / Visibilidad</th>
                    <th scope="col" class="px-6 py-3 text-right">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->puntosVenta as $pv)
                    <tr
                        class="odd:bg-white odd:dark:bg-gray-900 even:bg-gray-50 even:dark:bg-gray-800 border-b dark:border-gray-700 {{ !$pv->activo ? 'opacity-60 bg-gray-50' : '' }}">
                        <td class="px-6 py-4 font-bold text-gray-900 dark:text-white">
                            {{ $pv->clave }}
                        </td>
                        <td class="px-6 py-4 font-medium text-gray-900 dark:text-white">
                            {{ $pv->nombre }}
                        </td>
                        <td class="px-6 py-4">
                            <span class="font-mono text-xs bg-gray-100 dark:bg-gray-800 px-2 py-1 rounded border">
                                stock_{{ strtolower($pv->clave) }}
                            </span>
                        </td>
                        <td class="px-6 py-4 text-center">
                            @if ($pv->inventariable)
                                <span
                                    class="bg-blue-100 text-blue-800 text-xs font-semibold px-2.5 py-0.5 rounded dark:bg-blue-900 dark:text-blue-300">
                                    Sí
                                </span>
                            @else
                                <span
                                    class="bg-gray-100 text-gray-800 text-xs font-semibold px-2.5 py-0.5 rounded dark:bg-gray-700 dark:text-gray-300">
                                    No
                                </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-center">
                            @if ($pv->activo)
                                <span
                                    class="inline-flex items-center bg-green-100 text-green-800 text-xs font-semibold px-2.5 py-0.5 rounded-full dark:bg-green-900 dark:text-green-300">
                                    <span class="w-2 h-2 me-1 bg-green-500 rounded-full"></span>
                                    Visible
                                </span>
                            @else
                                <span
                                    class="inline-flex items-center bg-amber-100 text-amber-800 text-xs font-semibold px-2.5 py-0.5 rounded-full dark:bg-amber-900 dark:text-amber-300">
                                    <span class="w-2 h-2 me-1 bg-amber-500 rounded-full"></span>
                                    Oculto
                                </span>
                            @endif
                        </td>
                        <td class="px-6 py-4 text-right space-x-2">
                            {{-- Botón para Ocultar / Mostrar --}}
                            @if ($pv->activo)
                                <button type="button" wire:click="toggleVisibilidad('{{ $pv->clave }}')"
                                    wire:loading.attr="disabled" wire:target="toggleVisibilidad('{{ $pv->clave }}')"
                                    title="Ocultar punto de venta para los usuarios"
                                    class="inline-flex items-center text-xs font-medium px-2.5 py-1 text-amber-700 bg-amber-50 hover:bg-amber-100 border border-amber-300 rounded dark:bg-amber-900 dark:text-amber-300 disabled:opacity-50 disabled:cursor-not-allowed">
                                    <svg wire:loading.remove wire:target="toggleVisibilidad('{{ $pv->clave }}')" class="w-3.5 h-3.5 me-1" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18" />
                                    </svg>
                                    <svg wire:loading wire:target="toggleVisibilidad('{{ $pv->clave }}')" class="w-3.5 h-3.5 me-1 animate-spin text-amber-700 dark:text-amber-300" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <circle cx="50" cy="50" r="40" stroke="currentColor" stroke-width="10" opacity="0.25" fill="none"/>
                                        <path d="M90 50 A40 40 0 0 0 50 10" stroke="currentColor" stroke-width="10" stroke-linecap="round" fill="none"/>
                                    </svg>
                                    <span wire:loading.remove wire:target="toggleVisibilidad('{{ $pv->clave }}')">Ocultar</span>
                                    <span wire:loading wire:target="toggleVisibilidad('{{ $pv->clave }}')">Ocultando...</span>
                                </button>
                            @else
                                <button type="button" wire:click="toggleVisibilidad('{{ $pv->clave }}')"
                                    wire:loading.attr="disabled" wire:target="toggleVisibilidad('{{ $pv->clave }}')"
                                    title="Hacer visible el punto de venta a los usuarios"
                                    class="inline-flex items-center text-xs font-medium px-2.5 py-1 text-green-700 bg-green-50 hover:bg-green-100 border border-green-300 rounded dark:bg-green-900 dark:text-green-300 disabled:opacity-50 disabled:cursor-not-allowed">
                                    <svg wire:loading.remove wire:target="toggleVisibilidad('{{ $pv->clave }}')" class="w-3.5 h-3.5 me-1" fill="none" stroke="currentColor"
                                        viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                            d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z" />
                                    </svg>
                                    <svg wire:loading wire:target="toggleVisibilidad('{{ $pv->clave }}')" class="w-3.5 h-3.5 me-1 animate-spin text-green-700 dark:text-green-300" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <circle cx="50" cy="50" r="40" stroke="currentColor" stroke-width="10" opacity="0.25" fill="none"/>
                                        <path d="M90 50 A40 40 0 0 0 50 10" stroke="currentColor" stroke-width="10" stroke-linecap="round" fill="none"/>
                                    </svg>
                                    <span wire:loading.remove wire:target="toggleVisibilidad('{{ $pv->clave }}')">Mostrar</span>
                                    <span wire:loading wire:target="toggleVisibilidad('{{ $pv->clave }}')">Mostrando...</span>
                                </button>
                            @endif

                            {{-- Botón Editar --}}
                            <button type="button" wire:click="abrirModalEditar('{{ $pv->clave }}')"
                                class="inline-flex items-center text-xs font-medium px-2.5 py-1 text-blue-700 bg-blue-50 hover:bg-blue-100 border border-blue-300 rounded dark:bg-blue-900 dark:text-blue-300">
                                Editar
                            </button>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">
                            No se encontraron puntos de venta con los filtros seleccionados.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    <div class="mt-4">
        {{ $this->puntosVenta->links() }}
    </div>

    {{-- MODAL CREAR --}}
    @if ($modalCrear)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-lg max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800">
                    {{-- Overlay de Carga durante la creación --}}
                    <div wire:loading wire:target="guardarPuntoVenta"
                        class="absolute inset-0 z-50 flex flex-col items-center justify-center bg-white/90 dark:bg-gray-800/90 backdrop-blur-sm rounded-lg p-6">
                        <div class="flex flex-col items-center text-center max-w-sm">
                            <svg class="w-12 h-12 text-blue-600 animate-spin mb-4" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="#E5E7EB"/>
                                <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentColor"/>
                            </svg>
                            <h4 class="text-base font-bold text-gray-900 dark:text-white mb-1">
                                Guardando Punto de Venta...
                            </h4>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Configurando bodega, asociando recetas y zonas de impresión. Por favor espere un momento.
                            </p>
                        </div>
                    </div>

                    {{-- Header modal --}}
                    <div class="flex items-center justify-between p-4 md:p-5 border-b rounded-t dark:border-gray-600">
                        <div>
                            <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                                Nuevo Punto de Venta
                            </h3>
                            <p class="text-xs text-gray-500">Registra un punto y genera su bodega de inventario
                                automáticamente.</p>
                        </div>
                        <button type="button" wire:click="cerrarModalCrear"
                            class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ms-auto inline-flex justify-center items-center dark:hover:bg-gray-600 dark:hover:text-white">
                            <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                fill="none" viewBox="0 0 14 14">
                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                    stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                            </svg>
                            <span class="sr-only">Cerrar</span>
                        </button>
                    </div>

                    {{-- Formulario --}}
                    <form wire:submit.prevent="guardarPuntoVenta" class="p-4 md:p-5 space-y-4">
                        <div>
                            <label for="clave"
                                class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Clave del Punto de Venta <span class="text-red-500">*</span>
                            </label>
                            <input type="text" id="clave" wire:model="clave" maxlength="10"
                                placeholder="Ej. SNK, TERR, BAR2"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 uppercase dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                            @error('clave')
                                <span class="text-xs text-red-500 font-semibold">{{ $message }}</span>
                            @enderror
                            <p class="text-xs text-gray-500 mt-1">
                                Bodega asociada: <span
                                    class="font-mono font-bold text-blue-600 dark:text-blue-400">stock_{{ strtolower($clave ?: 'clave') }}</span>
                                (naturaleza INSUM)
                            </p>
                        </div>

                        <div>
                            <label for="nombre"
                                class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Nombre del Punto de Venta <span class="text-red-500">*</span>
                            </label>
                            <input type="text" id="nombre" wire:model="nombre" maxlength="80"
                                placeholder="Ej. SNACK BAR TERRAZA"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 uppercase dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                            @error('nombre')
                                <span class="text-xs text-red-500 font-semibold">{{ $message }}</span>
                            @enderror
                        </div>

                        {{-- Opciones de Inventariable y Visibilidad --}}
                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div
                                class="flex items-center p-3 border rounded-lg bg-gray-50 dark:bg-gray-700 border-gray-200 dark:border-gray-600">
                                <input id="inventariable" type="checkbox" wire:model.live="inventariable"
                                    class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded focus:ring-blue-500">
                                <label for="inventariable"
                                    class="ms-2 text-xs font-medium text-gray-900 dark:text-gray-300">
                                    Descontar de inventarios
                                </label>
                            </div>

                            <div
                                class="flex items-center p-3 border rounded-lg bg-gray-50 dark:bg-gray-700 border-gray-200 dark:border-gray-600">
                                <input id="activo" type="checkbox" wire:model="activo"
                                    class="w-4 h-4 text-green-600 bg-gray-100 border-gray-300 rounded focus:ring-green-500">
                                <label for="activo"
                                    class="ms-2 text-xs font-medium text-gray-900 dark:text-gray-300">
                                    Mostrar de inmediato (Visible)
                                </label>
                            </div>
                        </div>

                        {{-- Zona de Impresión --}}
                        <div>
                            <label for="id_zona_impresion"
                                class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Impresora de Comandas / Cocina
                            </label>
                            <select id="id_zona_impresion" wire:model="id_zona_impresion"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                <option value="">Sin impresora asignada</option>
                                @foreach ($this->zonasImpresion as $zona)
                                    <option value="{{ $zona->id }}">
                                        {{ $zona->descripcion ?? ($zona->nombre ?? 'Zona #' . $zona->id) }}</option>
                                @endforeach
                            </select>
                        </div>

                        {{-- Opciones automáticas --}}
                        <div class="space-y-2 border-t pt-3 dark:border-gray-600">
                            <p class="text-xs font-semibold uppercase text-gray-500">Automatizaciones:</p>
                            @if ($inventariable)
                                <div class="flex items-center">
                                    <input id="asociar_recetas" type="checkbox" wire:model="asociar_recetas"
                                        class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded focus:ring-blue-500">
                                    <label for="asociar_recetas"
                                        class="ms-2 text-xs text-gray-700 dark:text-gray-300">
                                        Vincular bodega stock_{{ strtolower($clave ?: 'clave') }} a recetas existentes
                                    </label>
                                </div>
                            @endif

                            <div class="flex items-center">
                                <input id="asociar_impresora" type="checkbox" wire:model="asociar_impresora"
                                    class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded focus:ring-blue-500">
                                <label for="asociar_impresora" class="ms-2 text-xs text-gray-700 dark:text-gray-300">
                                    Vincular impresora a platillos con "print default"
                                </label>
                            </div>
                        </div>

                        {{-- Footer modal --}}
                        <div class="flex items-center justify-end space-x-2 pt-4 border-t dark:border-gray-600">
                            <button type="button" wire:click="cerrarModalCrear"
                                wire:loading.attr="disabled" wire:target="guardarPuntoVenta"
                                class="text-gray-500 bg-white hover:bg-gray-100 rounded-lg border border-gray-200 text-sm font-medium px-4 py-2 hover:text-gray-900 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                Cancelar
                            </button>
                            <button type="submit"
                                wire:loading.attr="disabled" wire:target="guardarPuntoVenta"
                                class="inline-flex items-center text-white bg-blue-700 hover:bg-blue-800 font-medium rounded-lg text-sm px-4 py-2 dark:bg-blue-600 dark:hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed">
                                <span wire:loading.remove wire:target="guardarPuntoVenta">Guardar Punto de Venta</span>
                                <span wire:loading wire:target="guardarPuntoVenta" class="inline-flex items-center">
                                    <svg class="w-4 h-4 me-2 animate-spin" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="#E5E7EB"/>
                                        <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentColor"/>
                                    </svg>
                                    Guardando...
                                </span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif

    {{-- MODAL EDITAR --}}
    @if ($modalEditar)
        <div
            class="fixed inset-0 z-50 flex items-center justify-center overflow-x-hidden overflow-y-auto bg-black bg-opacity-60 backdrop-blur-sm">
            <div class="relative w-full max-w-lg max-h-full p-4">
                <div class="relative bg-white rounded-lg shadow-2xl dark:bg-gray-800">
                    {{-- Overlay de Carga durante la edición --}}
                    <div wire:loading wire:target="actualizarPuntoVenta"
                        class="absolute inset-0 z-50 flex flex-col items-center justify-center bg-white/90 dark:bg-gray-800/90 backdrop-blur-sm rounded-lg p-6">
                        <div class="flex flex-col items-center text-center max-w-sm">
                            <svg class="w-12 h-12 text-blue-600 animate-spin mb-4" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="#E5E7EB"/>
                                <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentColor"/>
                            </svg>
                            <h4 class="text-base font-bold text-gray-900 dark:text-white mb-1">
                                Actualizando Punto de Venta...
                            </h4>
                            <p class="text-xs text-gray-500 dark:text-gray-400">
                                Sincronizando información y bodegas asociadas. Por favor espere un momento.
                            </p>
                        </div>
                    </div>

                    <div class="flex items-center justify-between p-4 md:p-5 border-b rounded-t dark:border-gray-600">
                        <h3 class="text-xl font-semibold text-gray-900 dark:text-white">
                            Editar Punto de Venta: {{ $edit_clave }}
                        </h3>
                        <button type="button" wire:click="cerrarModalEditar"
                            class="text-gray-400 bg-transparent hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 ms-auto inline-flex justify-center items-center dark:hover:bg-gray-600 dark:hover:text-white">
                            <svg class="w-3 h-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                                fill="none" viewBox="0 0 14 14">
                                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                    stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                            </svg>
                        </button>
                    </div>

                    <form wire:submit.prevent="actualizarPuntoVenta" class="p-4 md:p-5 space-y-4">
                        <div>
                            <label class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">Clave</label>
                            <input type="text" value="{{ $edit_clave }}" disabled
                                class="bg-gray-100 border border-gray-300 text-gray-500 text-sm rounded-lg block w-full p-2.5 cursor-not-allowed dark:bg-gray-700 dark:border-gray-600 dark:text-gray-400">
                        </div>

                        <div>
                            <label for="edit_nombre"
                                class="block mb-1 text-sm font-medium text-gray-900 dark:text-white">
                                Nombre del Punto de Venta <span class="text-red-500">*</span>
                            </label>
                            <input type="text" id="edit_nombre" wire:model="edit_nombre" maxlength="80"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 uppercase dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                            @error('edit_nombre')
                                <span class="text-xs text-red-500 font-semibold">{{ $message }}</span>
                            @enderror
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <div
                                class="flex items-center p-3 border rounded-lg bg-gray-50 dark:bg-gray-700 border-gray-200 dark:border-gray-600">
                                <input id="edit_inventariable" type="checkbox" wire:model="edit_inventariable"
                                    class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded focus:ring-blue-500">
                                <label for="edit_inventariable"
                                    class="ms-2 text-xs font-medium text-gray-900 dark:text-gray-300">
                                    Descontar inventario
                                </label>
                            </div>

                            <div
                                class="flex items-center p-3 border rounded-lg bg-gray-50 dark:bg-gray-700 border-gray-200 dark:border-gray-600">
                                <input id="edit_activo" type="checkbox" wire:model="edit_activo"
                                    class="w-4 h-4 text-green-600 bg-gray-100 border-gray-300 rounded focus:ring-green-500">
                                <label for="edit_activo"
                                    class="ms-2 text-xs font-medium text-gray-900 dark:text-gray-300">
                                    Visible para usuarios
                                </label>
                            </div>
                        </div>

                        <div class="flex items-center justify-end space-x-2 pt-4 border-t dark:border-gray-600">
                            <button type="button" wire:click="cerrarModalEditar"
                                wire:loading.attr="disabled" wire:target="actualizarPuntoVenta"
                                class="text-gray-500 bg-white hover:bg-gray-100 rounded-lg border border-gray-200 text-sm font-medium px-4 py-2 hover:text-gray-900 dark:bg-gray-700 dark:text-gray-300 dark:border-gray-500 disabled:opacity-50 disabled:cursor-not-allowed">
                                Cancelar
                            </button>
                            <button type="submit"
                                wire:loading.attr="disabled" wire:target="actualizarPuntoVenta"
                                class="inline-flex items-center text-white bg-blue-700 hover:bg-blue-800 rounded-lg text-sm px-4 py-2 text-center dark:bg-blue-600 dark:hover:bg-blue-700 disabled:opacity-50 disabled:cursor-not-allowed">
                                <span wire:loading.remove wire:target="actualizarPuntoVenta">Guardar Cambios</span>
                                <span wire:loading wire:target="actualizarPuntoVenta" class="inline-flex items-center">
                                    <svg class="w-4 h-4 me-2 animate-spin" viewBox="0 0 100 101" fill="none" xmlns="http://www.w3.org/2000/svg">
                                        <path d="M100 50.5908C100 78.2051 77.6142 100.591 50 100.591C22.3858 100.591 0 78.2051 0 50.5908C0 22.9766 22.3858 0.59082 50 0.59082C77.6142 0.59082 100 22.9766 100 50.5908ZM9.08144 50.5908C9.08144 73.1895 27.4013 91.5094 50 91.5094C72.5987 91.5094 90.9186 73.1895 90.9186 50.5908C90.9186 27.9921 72.5987 9.67226 50 9.67226C27.4013 9.67226 9.08144 27.9921 9.08144 50.5908Z" fill="#E5E7EB"/>
                                        <path d="M93.9676 39.0409C96.393 38.4038 97.8624 35.9116 97.0079 33.5539C95.2932 28.8227 92.871 24.3692 89.8167 20.348C85.8452 15.1192 80.8826 10.7238 75.2124 7.41289C69.5422 4.10194 63.2754 1.94025 56.7698 1.05124C51.7666 0.367541 46.6976 0.446843 41.7345 1.27873C39.2613 1.69328 37.813 4.19778 38.4501 6.62326C39.0873 9.04874 41.5694 10.4717 44.0505 10.1071C47.8511 9.54855 51.7191 9.52689 55.5402 10.0491C60.8642 10.7766 65.9928 12.5457 70.6331 15.2552C75.2735 17.9648 79.3347 21.5619 82.5849 25.841C84.9175 28.9121 86.7997 32.2913 88.1811 35.8758C89.083 38.2158 91.5421 39.6781 93.9676 39.0409Z" fill="currentColor"/>
                                    </svg>
                                    Guardando...
                                </span>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>
