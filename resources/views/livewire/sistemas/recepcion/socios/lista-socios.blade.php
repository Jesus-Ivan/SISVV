<div class="ms-3 mx-3">
    <div class="flex gap-2 my-2 items-center">
        <!-- BARRA DE BUSQUEDA -->
        <div class="w-full max-w-sm">
            <label for="default-search"
                class="mb-2 text-sm font-medium text-gray-900 sr-only dark:text-white">Search</label>
            <div class="relative">
                <div class="absolute inset-y-0 start-0 flex items-center ps-3 pointer-events-none">
                    <svg class="w-4 h-4 text-gray-500 dark:text-gray-400" aria-hidden="true"
                        xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 20">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="m19 19-4-4m0-7A7 7 0 1 1 1 8a7 7 0 0 1 14 0Z" />
                    </svg>
                </div>
                <input wire:model.live.debounce.500ms="search" type="text" id="default-search"
                    class="block w-full p-2.5 ps-10 text-sm text-gray-900 border border-gray-300 rounded-lg bg-gray-50 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500"
                    placeholder="Nombre o numero de socio" />
            </div>
        </div>
        <!--Loading indicator-->
        <div wire:loading>
            @include('livewire.utils.loading', ['w' => 6, 'h' => 6])
        </div>
    </div>

    {{-- ALERTAS DE NOTIFICACIÓN --}}
    @if (session('success'))
        <div class="flex items-center p-4 my-2 text-green-800 border-t-4 border-green-300 bg-green-50 dark:text-green-400 dark:bg-gray-800 dark:border-green-800 rounded-b shadow-sm"
            role="alert">
            <svg class="flex-shrink-0 w-4 h-4 me-3" xmlns="http://www.w3.org/2000/svg" fill="currentColor"
                viewBox="0 0 20 20">
                <path
                    d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z" />
            </svg>
            <span class="text-sm font-medium">{{ session('success') }}</span>
        </div>
    @endif
    @if (session('fail'))
        <div class="flex items-center p-4 my-2 text-red-800 border-t-4 border-red-300 bg-red-50 dark:text-red-400 dark:bg-gray-800 dark:border-red-800 rounded-b shadow-sm"
            role="alert">
            <svg class="flex-shrink-0 w-4 h-4 me-3" xmlns="http://www.w3.org/2000/svg" fill="currentColor"
                viewBox="0 0 20 20">
                <path
                    d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z" />
            </svg>
            <span class="text-sm font-medium">{{ session('fail') }}</span>
        </div>
    @endif

    <div class="my-3">
        {{-- TABLA DE SOCIOS --}}
        <div class="relative overflow-x-auto shadow-md sm:rounded-lg">
            <table class="w-full text-sm text-left rtl:text-right text-gray-500 dark:text-gray-400">
                <thead class="text-xs text-gray-700 uppercase bg-gray-50 dark:bg-gray-700 dark:text-gray-400">
                    <tr>
                        <th scope="col" class="px-4 py-3">
                            SOCIO
                        </th>
                        <th scope="col" class="px-4 py-3">
                            MEMBRESÍAS
                        </th>
                        <th scope="col" class="px-4 py-3">
                            ESTADO
                        </th>
                        <th scope="col" class="px-4 py-3 text-center">
                            OPERACIONES
                        </th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($listaSocios as $socio)
                        <tr wire:key="socio-{{ $socio->id }}"
                            class="odd:bg-white odd:dark:bg-gray-900 even:bg-gray-50 even:dark:bg-gray-800 border-b dark:border-gray-700">
                            <td scope="row" class="px-4 py-3">
                                <div class="flex items-center gap-3">
                                    <img class="w-14 h-14 rounded-full object-cover flex-shrink-0"
                                        src="{{ asset($socio->img_path) }}" alt="Foto socio {{ $socio->id }}">
                                    <div class="dark:text-white">
                                        <div class="flex items-center gap-2 flex-wrap">
                                            <span class="text-xs font-semibold text-gray-500 dark:text-gray-400">#{{ $socio->id }}</span>
                                            @if ($socio->limite_integrantes_excepcion !== null)
                                                <span
                                                    class="inline-flex items-center px-2 py-0.5 text-xs font-semibold rounded bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300"
                                                    title="Límite excepcional gerencial de integrantes">
                                                    Excepción: máx. {{ $socio->limite_integrantes_excepcion }} int.
                                                </span>
                                            @endif
                                        </div>
                                        <div class="font-medium uppercase">
                                            {{ $socio->nombre . ' ' . $socio->apellido_p . ' ' . $socio->apellido_m }}
                                        </div>
                                        <div class="text-xs text-gray-500 dark:text-gray-400">
                                            Integrantes activos: {{ $socio->integrantes_socio_count }}
                                        </div>
                                    </div>
                                </div>
                            </td>
                            {{-- MEMBRESÍAS --}}
                            <td class="px-4 py-3">
                                @if ($socio->socioMembresias->isNotEmpty())
                                    <div class="flex flex-col gap-1">
                                        @foreach ($socio->socioMembresias as $sm)
                                            <div class="flex items-center gap-1.5 flex-wrap">
                                                <span class="text-xs font-medium text-gray-800 dark:text-gray-200">
                                                    {{ $sm->membresia?->descripcion ?? $sm->clave_membresia }}
                                                </span>
                                                <span
                                                    class="px-1.5 py-0.5 text-[11px] font-semibold rounded {{ $sm->estado === 'CAN' ? 'bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300' : ($sm->estado === 'ANU' ? 'bg-indigo-100 text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300' : ($sm->estado === 'INA' ? 'bg-yellow-100 text-yellow-800 dark:bg-yellow-900/40 dark:text-yellow-300' : 'bg-green-100 text-green-700 dark:bg-green-900/40 dark:text-green-300')) }}">
                                                    {{ $sm->estado }}
                                                </span>
                                            </div>
                                        @endforeach
                                    </div>
                                @else
                                    <span class="text-gray-400">N/R</span>
                                @endif
                            </td>
                            {{-- ESTADO --}}
                            <td class="px-4 py-3 whitespace-nowrap">
                                @if ($socio->deleted_at)
                                    <div class="text-red-600 font-bold">ELIMINADO</div>
                                    <div class="text-xs text-red-500">{{ $socio->deleted_at->format('Y-m-d H:i') }}</div>
                                @else
                                    <span class="text-green-600 font-bold">ACTIVO</span>
                                @endif
                            </td>
                            {{-- BOTÓN ÚNICO DE OPERACIONES --}}
                            <td class="px-4 py-3 text-center whitespace-nowrap">
                                <button type="button" wire:click="abrirOperaciones({{ $socio->id }})"
                                    wire:loading.attr="disabled" wire:target="abrirOperaciones({{ $socio->id }})"
                                    class="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-blue-700 border border-blue-700 rounded-lg hover:bg-blue-700 hover:text-white focus:ring-4 focus:outline-none focus:ring-blue-300 dark:border-blue-500 dark:text-blue-400 dark:hover:text-white dark:hover:bg-blue-600">
                                    <svg class="w-4 h-4" xmlns="http://www.w3.org/2000/svg" fill="none"
                                        viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor">
                                        <path stroke-linecap="round" stroke-linejoin="round"
                                            d="M10.5 6h9.75M10.5 6a1.5 1.5 0 1 1-3 0m3 0a1.5 1.5 0 1 0-3 0M3.75 6H7.5m3 12h9.75m-9.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-3.75 0H7.5m9-6h3.75m-3.75 0a1.5 1.5 0 0 1-3 0m3 0a1.5 1.5 0 0 0-3 0m-9.75 0h9.75" />
                                    </svg>
                                    <span>Operaciones</span>
                                </button>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            <div class="block w-full justify-end p-2">{{ $listaSocios->links() }}</div>
        </div>
    </div>

    {{-- MODAL CENTRALIZADO DE OPERACIONES EXCEPCIONALES --}}
    <div x-data="{ show: false, name: 'modalOperacionesSocio' }"
        x-show="show"
        x-on:open-modal.window="show = ($event.detail.name === name)"
        x-on:close-modal.window="show = false"
        x-on:keydown.escape.window="show = false"
        style="display: none;"
        class="fixed z-50 inset-0 flex items-center justify-center p-4">

        {{-- Fondo --}}
        <div x-on:click="show = false" class="fixed inset-0 bg-gray-900/60"></div>

        {{-- Contenedor Modal --}}
        <div class="relative z-10 w-full max-w-4xl max-h-[90vh] flex flex-col bg-white dark:bg-gray-800 rounded-lg shadow-xl border border-gray-200 dark:border-gray-700 overflow-hidden">
            @php
                $socioModal = $this->socioSeleccionado;
                $detallesInt = $this->detallesIntegrantesSeleccionado;
                $capacidadInt = $detallesInt['capacidad'];
            @endphp

            {{-- Encabezado --}}
            <div class="flex items-center justify-between px-5 py-4 border-b border-gray-200 dark:border-gray-700">
                <div>
                    <h3 class="text-lg font-bold text-gray-900 dark:text-white">
                        Operaciones Excepcionales
                        @if ($socioModal)
                            — Socio #{{ $socioModal->id }}
                        @endif
                    </h3>
                    @if ($socioModal)
                        <p class="text-xs text-gray-500 dark:text-gray-400 uppercase">
                            {{ trim("{$socioModal->nombre} {$socioModal->apellido_p} {$socioModal->apellido_m}") }}
                            @if ($socioModal->deleted_at)
                                <span class="ms-2 px-1.5 py-0.5 rounded bg-red-100 text-red-700 dark:bg-red-900/40 dark:text-red-300 font-semibold">
                                    ELIMINADO
                                </span>
                            @endif
                        </p>
                    @endif
                </div>
                <button type="button" wire:click="cerrarOperaciones"
                    class="text-gray-400 hover:bg-gray-200 hover:text-gray-900 rounded-lg text-sm w-8 h-8 inline-flex justify-center items-center dark:hover:bg-gray-700 dark:hover:text-white">
                    <svg class="w-3.5 h-3.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none"
                        viewBox="0 0 14 14">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                            d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6" />
                    </svg>
                </button>
            </div>

            {{-- Pestañas --}}
            @if ($socioModal)
                <div class="px-5 border-b border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40">
                    <ul class="flex flex-wrap -mb-px text-xs font-semibold text-center">
                        <li class="me-2">
                            <button type="button" wire:click="cambiarTab('general')"
                                class="inline-flex items-center px-3.5 py-2.5 border-b-2 transition {{ $tabActiva === 'general' ? 'text-blue-700 border-blue-700 dark:text-blue-400 dark:border-blue-400' : 'text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 dark:text-gray-400 dark:hover:text-gray-200' }}">
                                General
                            </button>
                        </li>
                        <li class="me-2">
                            <button type="button" wire:click="cambiarTab('cuotas')"
                                class="inline-flex items-center px-3.5 py-2.5 border-b-2 transition {{ $tabActiva === 'cuotas' ? 'text-blue-700 border-blue-700 dark:text-blue-400 dark:border-blue-400' : 'text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 dark:text-gray-400 dark:hover:text-gray-200' }}">
                                Cuotas personalizadas
                            </button>
                        </li>
                        <li class="me-2">
                            <button type="button" wire:click="cambiarTab('integrantes')"
                                class="inline-flex items-center gap-1.5 px-3.5 py-2.5 border-b-2 transition {{ $tabActiva === 'integrantes' ? 'text-blue-700 border-blue-700 dark:text-blue-400 dark:border-blue-400' : 'text-gray-500 border-transparent hover:text-gray-700 hover:border-gray-300 dark:text-gray-400 dark:hover:text-gray-200' }}">
                                <span>Integrantes y Excepción</span>
                                <span class="px-1.5 py-0.5 text-[10px] rounded-full bg-gray-200 text-gray-700 dark:bg-gray-700 dark:text-gray-300">
                                    {{ $detallesInt['activos']->count() }}/{{ $capacidadInt['limite'] === null ? '∞' : $capacidadInt['limite'] }}
                                </span>
                            </button>
                        </li>
                    </ul>
                </div>
            @endif

            {{-- Cuerpo con scroll --}}
            <div class="p-5 space-y-4 overflow-y-auto">
                @if ($modalSuccess)
                    <div class="p-3 text-sm text-green-800 rounded-lg bg-green-50 border border-green-200 dark:bg-green-900/30 dark:text-green-300 dark:border-green-800">
                        {{ $modalSuccess }}
                    </div>
                @endif
                @if ($modalError)
                    <div class="p-3 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200 dark:bg-red-900/30 dark:text-red-300 dark:border-red-800">
                        {{ $modalError }}
                    </div>
                @endif

                @if ($socioModal)
                    {{-- TAB 1: GENERAL (FIRMA, ESTADO DE CUENTA, BAJA/RESTAURAR) --}}
                    @if ($tabActiva === 'general')
                        <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
                            {{-- Firma --}}
                            <div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40 flex flex-col justify-between gap-3">
                                <div>
                                    <div class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">Firma Autorizada</div>
                                    <div class="mt-1 text-sm font-medium text-gray-900 dark:text-white">
                                        {{ $socioModal->firma ? 'Autorizada' : 'Deshabilitada' }}
                                    </div>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        Controla si el socio puede firmar notas en puntos de venta.
                                    </p>
                                </div>
                                @if ($socioModal->deleted_at)
                                    <span class="text-xs text-gray-400">No disponible (socio eliminado)</span>
                                @else
                                    <button type="button" wire:click="toggleFirma({{ $socioModal->id }})"
                                        wire:loading.attr="disabled"
                                        class="w-full px-3 py-2 text-xs font-semibold rounded-lg border transition {{ $socioModal->firma ? 'text-amber-700 bg-amber-50 border-amber-300 hover:bg-amber-100 dark:bg-amber-900/30 dark:text-amber-300 dark:border-amber-700' : 'text-green-700 bg-green-50 border-green-300 hover:bg-green-100 dark:bg-green-900/30 dark:text-green-300 dark:border-green-700' }}">
                                        {{ $socioModal->firma ? 'Deshabilitar firma' : 'Habilitar firma' }}
                                    </button>
                                @endif
                            </div>

                            {{-- Estado de Cuenta Pendiente --}}
                            <div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40 flex flex-col justify-between gap-3">
                                <div>
                                    <div class="text-xs font-semibold uppercase text-gray-500 dark:text-gray-400">Estado de Cuenta</div>
                                    <div class="mt-1 text-sm font-medium text-gray-900 dark:text-white">
                                        Cargos pendientes por cobrar
                                    </div>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        Abre el reporte PDF con todos los conceptos pendientes del socio.
                                    </p>
                                </div>
                                <a href="{{ $this->generarEdoCuenta($socioModal->id) }}" target="_blank"
                                    class="w-full text-center px-3 py-2 text-xs font-semibold rounded-lg border border-gray-700 text-gray-700 hover:bg-gray-700 hover:text-white dark:border-gray-500 dark:text-gray-200 dark:hover:bg-gray-600">
                                    Ver pendientes (PDF)
                                </a>
                            </div>
                        </div>

                        {{-- Ciclo de Vida del Socio (Baja definitiva / Restaurar) --}}
                        @php
                            $ultimaBajaDef = $this->ultimaBajaDefinitivaSeleccionado;
                        @endphp
                        <div class="p-4 rounded-lg border {{ $socioModal->deleted_at ? 'border-green-200 bg-green-50/50 dark:border-green-800 dark:bg-green-900/20' : 'border-red-200 bg-red-50/50 dark:border-red-800 dark:bg-red-900/20' }} space-y-3">
                            <div class="flex items-start justify-between gap-3 flex-wrap">
                                <div>
                                    <div class="text-xs font-semibold uppercase {{ $socioModal->deleted_at ? 'text-green-700 dark:text-green-300' : 'text-red-700 dark:text-red-300' }}">
                                        {{ $socioModal->deleted_at ? 'Restauración de Socio' : 'Baja Definitiva de Socio' }}
                                    </div>
                                    <p class="mt-0.5 text-xs text-gray-600 dark:text-gray-300">
                                        {{ $socioModal->deleted_at
                                            ? 'Reingresa al socio eliminado restaurando su registro y membresías.'
                                            : 'Aplica baja definitiva (SoftDelete), libera casilleros y elimina cuotas de locker.' }}
                                    </p>
                                    @if ($socioModal->deleted_at && $ultimaBajaDef && $ultimaBajaDef->descripcion)
                                        <p class="mt-1.5 text-xs text-red-800 dark:text-red-300">
                                            <strong>Motivo de baja registrado:</strong> {{ $ultimaBajaDef->descripcion }}
                                            <span class="text-[11px] text-gray-500 dark:text-gray-400">
                                                ({{ $ultimaBajaDef->usuario_nombre }} · {{ $ultimaBajaDef->created_at?->format('Y-m-d H:i') }})
                                            </span>
                                        </p>
                                    @endif
                                </div>
                            </div>

                            @if ($socioModal->deleted_at)
                                <div class="flex flex-col sm:flex-row gap-2 items-stretch sm:items-end">
                                    <div class="flex-1">
                                        <label for="motivoReactivacionSocio"
                                            class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                                            Motivo / observaciones de reactivación (opcional)
                                        </label>
                                        <input id="motivoReactivacionSocio" type="text" maxlength="500"
                                            wire:model="motivoReactivacionSocio"
                                            placeholder="Ej. Reingreso autorizado por gerencia, liquidación de adeudo..."
                                            class="w-full p-2 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg focus:ring-green-500 focus:border-green-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                    </div>
                                    <button type="button" wire:click="restoreSocio({{ $socioModal->id }})"
                                        wire:confirm="¿Deseas reingresar al socio {{ $socioModal->id }}?"
                                        class="px-3.5 py-2 text-xs font-semibold text-white bg-green-700 hover:bg-green-800 rounded-lg whitespace-nowrap">
                                        Restaurar socio
                                    </button>
                                </div>
                            @else
                                <div class="flex flex-col sm:flex-row gap-2 items-stretch sm:items-end">
                                    <div class="flex-1">
                                        <label for="motivoBajaDefinitiva"
                                            class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                                            Motivo / observaciones (opcional)
                                        </label>
                                        <input id="motivoBajaDefinitiva" type="text" maxlength="500"
                                            wire:model="motivoBajaDefinitiva"
                                            placeholder="Ej. Solicitud por escrito, cambio de residencia, autorización gerencial..."
                                            class="w-full p-2 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg focus:ring-red-500 focus:border-red-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                    </div>
                                    <button type="button" wire:click="deleteSocio({{ $socioModal->id }})"
                                        wire:confirm="¿Estás seguro de que quieres dar de baja definitiva al socio {{ $socioModal->id }}?"
                                        class="px-3.5 py-2 text-xs font-semibold text-white bg-red-700 hover:bg-red-800 rounded-lg whitespace-nowrap">
                                        Baja definitiva
                                    </button>
                                </div>
                            @endif
                        </div>

                    {{-- TAB 2: CUOTAS PERSONALIZADAS (EMBEBIDO) --}}
                    @elseif ($tabActiva === 'cuotas')
                        @if ($socioModal->deleted_at)
                            <div class="p-4 text-sm text-gray-600 dark:text-gray-300 bg-gray-50 dark:bg-gray-900/40 border border-gray-200 dark:border-gray-700 rounded-lg">
                                La edición de cuotas personalizadas no está disponible mientras el socio se encuentre en baja definitiva.
                            </div>
                        @else
                            <livewire:sistemas.recepcion.editar-cuotas :socio="$socioModal"
                                :key="'editar-cuotas-' . $socioModal->id" />
                        @endif

                    {{-- TAB 3: INTEGRANTES Y EXCEPCIÓN --}}
                    @elseif ($tabActiva === 'integrantes')
                        @php
                            $ultimaExcepcion = $detallesInt['ultima_excepcion'] ?? null;
                        @endphp
                        <div class="p-4 rounded-lg border border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40 space-y-3">
                            <div>
                                <h4 class="text-xs font-semibold uppercase text-gray-700 dark:text-gray-300">
                                    Excepción de Integrantes y Reactivación Directa
                                </h4>
                                <p class="text-xs text-gray-500 dark:text-gray-400">
                                    Cupo actual: <strong>{{ $capacidadInt['actuales'] }}</strong> activo(s) /
                                    límite efectivo:
                                    <strong>{{ $capacidadInt['limite'] === null ? 'Sin límite' : $capacidadInt['limite'] }}</strong>
                                    @if ($socioModal->limite_integrantes_excepcion !== null)
                                        (Excepción activa: {{ $socioModal->limite_integrantes_excepcion }})
                                    @else
                                        (Regla estándar)
                                    @endif
                                </p>
                                @if ($socioModal->limite_integrantes_excepcion !== null && $ultimaExcepcion && $ultimaExcepcion->descripcion)
                                    <p class="mt-1 text-xs text-amber-800 dark:text-amber-300">
                                        <strong>Motivo / autorización:</strong> {{ $ultimaExcepcion->descripcion }}
                                        <span class="text-[11px] text-gray-500 dark:text-gray-400">
                                            ({{ $ultimaExcepcion->usuario_nombre }} · {{ $ultimaExcepcion->created_at?->format('Y-m-d H:i') }})
                                        </span>
                                    </p>
                                @endif
                            </div>

                            <div class="grid grid-cols-1 sm:grid-cols-12 gap-2 items-end">
                                <div class="sm:col-span-3">
                                    <label for="limiteExcepcionInput"
                                        class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                                        Límite excepcional
                                    </label>
                                    <input id="limiteExcepcionInput" type="number" min="1" max="255"
                                        wire:model="limiteExcepcionInput" placeholder="Vacío = estándar"
                                        class="w-full p-2 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                </div>
                                <div class="sm:col-span-5">
                                    <label for="motivoExcepcion"
                                        class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">
                                        Motivo / autorización (opcional)
                                    </label>
                                    <input id="motivoExcepcion" type="text" maxlength="255"
                                        wire:model="motivoExcepcion" placeholder="Ej. Autorizado por gerencia"
                                        class="w-full p-2 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                </div>
                                <div class="sm:col-span-4 flex gap-1.5">
                                    <button type="button" wire:click="guardarExcepcionIntegrantes"
                                        class="flex-1 px-3 py-2 text-xs font-semibold text-white bg-blue-700 hover:bg-blue-800 rounded-lg">
                                        Guardar
                                    </button>
                                    @if ($socioModal->limite_integrantes_excepcion !== null)
                                        <button type="button" wire:click="quitarExcepcionIntegrantes"
                                            class="px-2.5 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-300 hover:bg-gray-100 rounded-lg dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600">
                                            Quitar
                                        </button>
                                    @endif
                                </div>
                            </div>

                            {{-- Integrantes activos y eliminados --}}
                            <div class="grid grid-cols-1 md:grid-cols-2 gap-3 pt-2 border-t border-gray-200 dark:border-gray-700">
                                <div>
                                    <div class="text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
                                        Integrantes activos ({{ $detallesInt['activos']->count() }})
                                    </div>
                                    @forelse ($detallesInt['activos'] as $intActivo)
                                        <div class="flex items-center justify-between py-1.5 px-2 mb-1 text-xs rounded bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700">
                                            <span class="font-medium text-gray-800 dark:text-gray-200">
                                                #{{ $intActivo->id }} — {{ trim("{$intActivo->nombre_integrante} {$intActivo->apellido_p_integrante} {$intActivo->apellido_m_integrante}") }}
                                            </span>
                                            <span class="text-[11px] text-gray-500">{{ $intActivo->parentesco }}</span>
                                        </div>
                                    @empty
                                        <p class="text-xs text-gray-400">Sin integrantes activos.</p>
                                    @endforelse
                                </div>

                                <div>
                                    <div class="text-xs font-semibold text-gray-700 dark:text-gray-300 mb-1.5">
                                        Integrantes eliminados ({{ $detallesInt['eliminados']->count() }})
                                    </div>
                                    @if (!$socioModal->deleted_at && $detallesInt['eliminados']->isNotEmpty())
                                        <div class="mb-2">
                                            <label for="motivoReactivacionIntegrante"
                                                class="block text-[11px] font-medium text-gray-600 dark:text-gray-400 mb-1">
                                                Motivo / observaciones al reactivar (opcional)
                                            </label>
                                            <input id="motivoReactivacionIntegrante" type="text" maxlength="500"
                                                wire:model="motivoReactivacionIntegrante"
                                                placeholder="Ej. Reincorporación autorizada por gerencia..."
                                                class="w-full p-1.5 text-xs text-gray-900 bg-white border border-gray-300 rounded-lg focus:ring-green-500 focus:border-green-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                                        </div>
                                    @endif
                                    @forelse ($detallesInt['eliminados'] as $intElim)
                                        <div class="flex items-center justify-between gap-2 py-1.5 px-2 mb-1 text-xs rounded bg-white dark:bg-gray-800 border border-gray-200 dark:border-gray-700">
                                            <div class="min-w-0">
                                                <div class="font-medium text-gray-800 dark:text-gray-200 truncate">
                                                    #{{ $intElim->id }} — {{ trim("{$intElim->nombre_integrante} {$intElim->apellido_p_integrante} {$intElim->apellido_m_integrante}") }}
                                                </div>
                                                <div class="text-[11px] text-gray-400">
                                                    Baja: {{ $intElim->deleted_at?->format('Y-m-d') }}
                                                </div>
                                            </div>
                                            @if (!$socioModal->deleted_at)
                                                <button type="button" wire:click="reactivarIntegrante({{ $intElim->id }})"
                                                    wire:confirm="¿Deseas reactivar al integrante #{{ $intElim->id }}?"
                                                    class="flex-shrink-0 px-2.5 py-1 text-xs font-semibold text-green-700 border border-green-600 rounded hover:bg-green-600 hover:text-white dark:text-green-400 dark:border-green-500">
                                                    Reactivar
                                                </button>
                                            @endif
                                        </div>
                                    @empty
                                        <p class="text-xs text-gray-400">Sin integrantes eliminados.</p>
                                    @endforelse
                                </div>
                            </div>
                        </div>
                    @endif
                @endif
            </div>

            {{-- Pie --}}
            <div class="flex justify-end px-5 py-3 border-t border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-900/40">
                <button type="button" wire:click="cerrarOperaciones"
                    class="px-4 py-2 text-xs font-semibold text-gray-700 bg-white border border-gray-300 rounded-lg hover:bg-gray-100 dark:bg-gray-700 dark:text-gray-200 dark:border-gray-600">
                    Cerrar
                </button>
            </div>
        </div>
    </div>
</div>
