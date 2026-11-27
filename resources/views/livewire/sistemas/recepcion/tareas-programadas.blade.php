<div class="mx-4 my-2">
    {{-- Notificaciones Flash --}}
    @if (session('success'))
        <div class="flex items-center p-4 mb-4 text-green-800 border-t-4 border-green-300 bg-green-50 dark:text-green-400 dark:bg-gray-800 dark:border-green-800 rounded-b shadow-sm" role="alert">
            <svg class="flex-shrink-0 w-4 h-4 me-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
            </svg>
            <span class="text-sm font-medium">{{ session('success') }}</span>
        </div>
    @endif

    @if (session('fail'))
        <div class="flex items-center p-4 mb-4 text-red-800 border-t-4 border-red-300 bg-red-50 dark:text-red-400 dark:bg-gray-800 dark:border-red-800 rounded-b shadow-sm" role="alert">
            <svg class="flex-shrink-0 w-4 h-4 me-3" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
            </svg>
            <span class="text-sm font-medium">{{ session('fail') }}</span>
        </div>
    @endif

    {{-- Encabezado Principal --}}
    <div class="mb-4 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <h2 class="text-2xl font-bold tracking-tight text-gray-900 dark:text-white">
                Automatización de Tareas Programadas
            </h2>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                Gestión, agendamiento y monitoreo de tareas automáticas de socios, membresías, cuotas y firmas.
            </p>
        </div>
    </div>

    {{-- TARJETA: FORMULARIO DE PROGRAMACIÓN DE TAREA --}}
    <div class="p-6 mb-6 bg-white border border-gray-200 rounded-lg shadow dark:bg-gray-800 dark:border-gray-700">
        <h3 class="mb-4 text-lg font-semibold text-gray-900 dark:text-white flex items-center gap-2">
            <svg class="w-5 h-5 text-blue-600 dark:text-blue-500" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 20">
                <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 1v3m5-3v3m5-3v3M1 7h18M5 11h10M2 3h16a1 1 0 0 1 1 1v14a1 1 0 0 1-1 1H2a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1Z"/>
            </svg>
            Programar Nueva Tarea
        </h3>

        <form wire:submit.prevent="programar">
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-4">
                {{-- Momento de Ejecución --}}
                <div>
                    <label for="momento_ejecucion" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                        Momento de Ejecución <span class="text-red-500">*</span>
                    </label>
                    <select id="momento_ejecucion" wire:model.live="momento_ejecucion"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                        <option value="{{ \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION }}">Pre-Facturación Mensual (Automática)</option>
                        <option value="{{ \App\Models\TareaProgramada::MOMENTO_FUERA_CICLO }}">Fuera de Ciclo (En Fecha y Hora)</option>
                    </select>
                    @error('momento_ejecucion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                {{-- Tipo de Tarea --}}
                <div>
                    <label for="tipo_tarea" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                        Tipo de Operación <span class="text-red-500">*</span>
                    </label>
                    <select id="tipo_tarea" wire:model.live="tipo_tarea"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                        @foreach ($this->tiposTareaDisponibles as $key => $label)
                            <option value="{{ $key }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('tipo_tarea') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                </div>

                {{-- Fecha y Hora Programada (Condicional si es FUERA_CICLO) --}}
                @if ($momento_ejecucion === \App\Models\TareaProgramada::MOMENTO_FUERA_CICLO)
                    <div>
                        <label for="fecha_programada" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                            Fecha y Hora de Ejecución <span class="text-red-500">*</span>
                        </label>
                        <input type="datetime-local" id="fecha_programada" wire:model="fecha_programada"
                            class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                        @error('fecha_programada') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                @else
                    <div>
                        <label for="ciclo_facturacion" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                            Ciclo de Facturación Objetivo (Mes / Año)
                        </label>
                        <input type="month" id="ciclo_facturacion" wire:model="ciclo_facturacion"
                            class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                            ℹ️ Se ejecutará antes de generar los cargos de este ciclo (ej. 2026-12, 2027-02). Vacío = Próximo corte.
                        </p>
                        @error('ciclo_facturacion') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                @endif
            </div>

            {{-- SECCIÓN REACTIVA DINÁMICA DE PARÁMETROS --}}
            <div class="border-t border-gray-200 dark:border-gray-700 pt-4 mb-4">
                <h4 class="mb-3 text-sm font-semibold uppercase tracking-wider text-gray-700 dark:text-gray-300">
                    Parámetros de la Tarea: {{ $this->tiposTareaDisponibles[$tipo_tarea] ?? $tipo_tarea }}
                </h4>

                {{-- Recordatorio visual permanente para Baja de Membresía Específica --}}
                @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_BAJA_MEMBRESIA)
                    <div class="flex items-start p-3 mb-4 text-sm text-amber-800 border border-amber-300 rounded-lg bg-amber-50 dark:bg-amber-900/30 dark:text-amber-300 dark:border-amber-700" role="alert">
                        <svg class="flex-shrink-0 inline w-4 h-4 me-3 mt-0.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                        </svg>
                        <div>
                            <span class="font-semibold">Recordatorio:</span> Este tipo de tarea solo aplica para socios que cuentan con <strong>más de 1 membresía activa</strong>. Si desea suspender la única membresía del socio, utilice <em>Baja Temporal</em> o <em>Baja Definitiva</em>.
                        </div>
                    </div>

                    @if ($id_socio && $this->socioSeleccionado && $this->membresiasSocio->count() < 2)
                        <div class="flex items-start p-3 mb-4 text-sm text-red-800 border border-red-300 rounded-lg bg-red-50 dark:bg-red-900/30 dark:text-red-300 dark:border-red-700" role="alert">
                            <svg class="flex-shrink-0 inline w-4 h-4 me-3 mt-0.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                                <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                            </svg>
                            <div>
                                El socio #{{ $id_socio }} cuenta actualmente con <strong>{{ $this->membresiasSocio->count() }}</strong> membresía(s) activa(s). No es posible dar de baja su única membresía.
                            </div>
                        </div>
                    @endif
                @endif

                {{-- Advertencia automática sobre pérdida/reducción de integrantes en cambio o baja de membresía --}}
                @if ($this->advertenciaIntegrantes)
                    <div class="flex items-start p-3 mb-4 text-sm text-red-800 border border-red-300 rounded-lg bg-red-50 dark:bg-red-900/30 dark:text-red-300 dark:border-red-700" role="alert">
                        <svg class="flex-shrink-0 inline w-4 h-4 me-3 mt-0.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                        </svg>
                        <div>
                            <span class="font-semibold">Impacto en Integrantes:</span> {{ $this->advertenciaIntegrantes['mensaje'] }}
                        </div>
                    </div>
                @endif

                {{-- Bloqueo / advertencia por capacidad de integrantes al reactivar integrante --}}
                @if ($this->advertenciaCapacidadIntegrantes)
                    <div class="flex items-start p-3 mb-4 text-sm text-red-800 border border-red-300 rounded-lg bg-red-50 dark:bg-red-900/30 dark:text-red-300 dark:border-red-700" role="alert">
                        <svg class="flex-shrink-0 inline w-4 h-4 me-3 mt-0.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 20 20">
                            <path d="M10 .5a9.5 9.5 0 1 0 9.5 9.5A9.51 9.51 0 0 0 10 .5ZM9.5 4a1.5 1.5 0 1 1 0 3 1.5 1.5 0 0 1 0-3ZM12 15H8a1 1 0 0 1 0-2h1v-3H8a1 1 0 0 1 0-2h2a1 1 0 0 1 1 1v4h1a1 1 0 0 1 0 2Z"/>
                        </svg>
                        <div>
                            <span class="font-semibold">Restricción de Cupo de Integrantes:</span> {{ $this->advertenciaCapacidadIntegrantes }}
                        </div>
                    </div>
                @endif

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {{-- Input reactivo de Socio --}}
                    @if (!in_array($tipo_tarea, [
                        \App\Models\TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
                        \App\Models\TareaProgramada::TIPO_ACTUALIZAR_CUOTA,
                    ]))
                        <div>
                            <label for="id_socio" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                ID de Socio
                                @if (!in_array($tipo_tarea, [
                                    \App\Models\TareaProgramada::TIPO_BAJA_INTEGRANTE,
                                    \App\Models\TareaProgramada::TIPO_REACTIVACION_INTEGRANTE,
                                    \App\Models\TareaProgramada::TIPO_BAJA_CUOTA_FIJA,
                                    \App\Models\TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA,
                                ]))
                                    <span class="text-red-500">*</span>
                                @endif
                            </label>
                            <input type="number" id="id_socio" wire:model.live.debounce.300ms="id_socio" placeholder="Ej. 1024"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                            @if ($id_socio)
                                @if ($this->socioSeleccionado)
                                    <p class="mt-1 text-xs text-green-700 dark:text-green-400">
                                        Socio: {{ trim("{$this->socioSeleccionado->nombre} {$this->socioSeleccionado->apellido_p} {$this->socioSeleccionado->apellido_m}") }}
                                        @if ($this->socioSeleccionado->trashed())
                                            <span class="font-semibold text-red-600 dark:text-red-400">(Eliminado)</span>
                                        @endif
                                    </p>
                                @else
                                    <p class="mt-1 text-xs text-amber-600 dark:text-amber-400">
                                        No se encontró un socio con el ID #{{ $id_socio }}.
                                    </p>
                                @endif
                            @endif
                            @error('id_socio') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Selector de Integrante dependiente de Socio --}}
                    @if (in_array($tipo_tarea, [
                        \App\Models\TareaProgramada::TIPO_BAJA_INTEGRANTE,
                        \App\Models\TareaProgramada::TIPO_REACTIVACION_INTEGRANTE,
                    ]))
                        <div>
                            <label for="id_integrante" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Integrante <span class="text-red-500">*</span>
                            </label>
                            <select id="id_integrante" wire:model="id_integrante"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                @if (!$id_socio)
                                    <option value="">Ingrese primero el ID de Socio</option>
                                @elseif ($this->integrantesSocio->isEmpty())
                                    <option value="">
                                        Sin integrantes {{ $tipo_tarea === \App\Models\TareaProgramada::TIPO_REACTIVACION_INTEGRANTE ? 'en baja' : 'activos' }} para este socio
                                    </option>
                                @else
                                    <option value="">Seleccione un integrante</option>
                                    @foreach ($this->integrantesSocio as $integrante)
                                        <option value="{{ $integrante->id }}">
                                            #{{ $integrante->id }} - {{ trim("{$integrante->nombre_integrante} {$integrante->apellido_p_integrante} {$integrante->apellido_m_integrante}") }} ({{ $integrante->parentesco ?? 'Integrante' }})
                                        </option>
                                    @endforeach
                                @endif
                            </select>
                            @error('id_integrante') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Input Clave Anterior y Nueva (Cambio de Membresía) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_CAMBIO_MEMBRESIA)
                        <div>
                            <label for="clave_anterior" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Clave Membresía Actual <span class="text-red-500">*</span>
                            </label>
                            <select id="clave_anterior" wire:model.live="clave_anterior"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="">Seleccione Clave Actual</option>
                                @if ($id_socio && $this->membresiasSocio->isNotEmpty())
                                    @foreach ($this->membresiasSocio as $sm)
                                        <option value="{{ $sm->clave_membresia }}" @disabled($sm->estado === 'ANU')>
                                            {{ $sm->clave_membresia }} - {{ $sm->membresia?->descripcion ?? $sm->clave_membresia }} ({{ $sm->estado }})@if($sm->estado === 'ANU') — Bloqueada por anualidad @endif
                                        </option>
                                    @endforeach
                                @else
                                    @foreach ($this->catalogoMembresias as $mem)
                                        <option value="{{ $mem->clave }}">{{ $mem->clave }} - {{ $mem->descripcion }}</option>
                                    @endforeach
                                @endif
                            </select>
                            @error('clave_anterior') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="nueva_clave" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Nueva Clave Membresía <span class="text-red-500">*</span>
                            </label>
                            <select id="nueva_clave" wire:model.live="nueva_clave"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="">Seleccione Nueva Clave</option>
                                @foreach ($this->catalogoMembresias as $mem)
                                    <option value="{{ $mem->clave }}">{{ $mem->clave }} - {{ $mem->descripcion }}</option>
                                @endforeach
                            </select>
                            @error('nueva_clave') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Input Clave Membresía Única (sin REACTIVACION_SOCIO) --}}
                    @if (in_array($tipo_tarea, [
                        \App\Models\TareaProgramada::TIPO_ASIGNACION_MEMBRESIA,
                        \App\Models\TareaProgramada::TIPO_BAJA_MEMBRESIA,
                        \App\Models\TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA,
                    ]))
                        <div>
                            <label for="clave_membresia" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Clave Membresía <span class="text-red-500">*</span>
                            </label>
                            <select id="clave_membresia" wire:model.live="clave_membresia"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                @if (in_array($tipo_tarea, [
                                    \App\Models\TareaProgramada::TIPO_BAJA_MEMBRESIA,
                                    \App\Models\TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA,
                                ]))
                                    @if (!$id_socio)
                                        <option value="">Ingrese primero el ID de Socio</option>
                                    @elseif ($this->membresiasSocio->isEmpty())
                                        <option value="">El socio no tiene membresías activas</option>
                                    @else
                                        <option value="">Seleccione Membresía del Socio</option>
                                        @foreach ($this->membresiasSocio as $sm)
                                            <option value="{{ $sm->clave_membresia }}" @disabled($sm->estado === 'ANU')>
                                                {{ $sm->clave_membresia }} - {{ $sm->membresia?->descripcion ?? $sm->clave_membresia }} ({{ $sm->estado }})@if($sm->estado === 'ANU') — Bloqueada por anualidad @endif
                                            </option>
                                        @endforeach
                                    @endif
                                @else
                                    <option value="">Seleccione Membresía</option>
                                    @foreach ($this->catalogoMembresias as $mem)
                                        <option value="{{ $mem->clave }}">{{ $mem->clave }} - {{ $mem->descripcion }}</option>
                                    @endforeach
                                @endif
                            </select>
                            @error('clave_membresia') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Nuevo Estado de Membresía (CAMBIO_ESTADO_MEMBRESIA) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_CAMBIO_ESTADO_MEMBRESIA)
                        <div>
                            <label for="nuevo_estado_membresia" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Nuevo Estado Operativo <span class="text-red-500">*</span>
                            </label>
                            <select id="nuevo_estado_membresia" wire:model="nuevo_estado_membresia"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="INA">INA - Inactiva</option>
                                <option value="MEN">MEN - Activa Mensual</option>
                            </select>
                            @error('nuevo_estado_membresia') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Input Cuota de Catálogo --}}
                    @if (in_array($tipo_tarea, [
                        \App\Models\TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
                        \App\Models\TareaProgramada::TIPO_ACTUALIZAR_CUOTA,
                        \App\Models\TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA,
                    ]))
                        <div>
                            <label for="id_cuota" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Cuota de Catálogo <span class="text-red-500">*</span>
                            </label>
                            <select id="id_cuota" wire:model="id_cuota"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="">Seleccione Cuota</option>
                                @foreach ($this->catalogoCuotas as $c)
                                    <option value="{{ $c->id }}">#{{ $c->id }} - {{ $c->descripcion }} (${{ number_format($c->monto, 2) }})</option>
                                @endforeach
                            </select>
                            @error('id_cuota') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Selector Múltiple de Cuotas Fijas Adicionales (BAJA_CUOTA_FIJA) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_BAJA_CUOTA_FIJA)
                        <div class="md:col-span-2 lg:col-span-2">
                            <label class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Cuotas Fijas Adicionales a Dar de Baja <span class="text-red-500">*</span>
                            </label>
                            @if (!$id_socio)
                                <div class="p-3 text-xs text-gray-600 bg-gray-50 border border-gray-200 rounded-lg dark:bg-gray-700 dark:border-gray-600 dark:text-gray-300">
                                    Ingrese el ID de Socio para visualizar sus cuotas fijas adicionales activas.
                                </div>
                            @elseif ($this->cuotasFijasAdicionalesSocio->isEmpty())
                                <div class="p-3 text-xs text-amber-700 bg-amber-50 border border-amber-200 rounded-lg dark:bg-amber-900/30 dark:border-amber-700 dark:text-amber-300">
                                    El socio #{{ $id_socio }} no tiene cuotas fijas adicionales activas (las cuotas ligadas a membresía están protegidas).
                                </div>
                            @else
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-2 p-3 bg-gray-50 border border-gray-200 rounded-lg max-h-48 overflow-y-auto dark:bg-gray-700 dark:border-gray-600">
                                    @foreach ($this->cuotasFijasAdicionalesSocio as $sc)
                                        <label wire:key="cuota-adic-{{ $sc->id }}" for="cuota_socio_{{ $sc->id }}" class="flex items-start gap-2 p-2 rounded border border-gray-200 bg-white dark:bg-gray-800 dark:border-gray-600 cursor-pointer hover:bg-blue-50 dark:hover:bg-gray-600">
                                            <input type="checkbox" id="cuota_socio_{{ $sc->id }}" wire:model="id_socio_cuotas" value="{{ $sc->id }}"
                                                class="mt-0.5 w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded focus:ring-blue-500 dark:bg-gray-700 dark:border-gray-600" />
                                            <span class="text-xs text-gray-800 dark:text-gray-200">
                                                <strong>#{{ $sc->id }}</strong> - {{ $sc->cuota?->descripcion }}
                                                <span class="block text-gray-500 dark:text-gray-400">
                                                    ${{ number_format((float) ($sc->monto_personalizado ?? $sc->cuota?->monto ?? 0), 2) }}
                                                    @if ($sc->locker)
                                                        · Locker #{{ $sc->locker->numero }} ({{ $sc->locker->seccion }})
                                                    @endif
                                                </span>
                                            </span>
                                        </label>
                                    @endforeach
                                </div>
                            @endif
                            @error('id_socio_cuotas') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                            @error('id_socio_cuota') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Selector de Cuota de Socio (ACTUALIZACION_CUOTA_PERSONALIZADA) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA)
                        <div>
                            <label for="id_socio_cuota" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Cuota Fija del Socio <span class="text-red-500">*</span>
                            </label>
                            <select id="id_socio_cuota" wire:model="id_socio_cuota"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                @if (!$id_socio)
                                    <option value="">Ingrese primero el ID de Socio</option>
                                @elseif ($this->todasCuotasFijasSocio->isEmpty())
                                    <option value="">El socio no tiene cuotas fijas activas</option>
                                @else
                                    <option value="">Seleccione cuota del socio</option>
                                    @foreach ($this->todasCuotasFijasSocio as $sc)
                                        <option value="{{ $sc->id }}">
                                            #{{ $sc->id }} - {{ $sc->cuota?->descripcion }} (${{ number_format((float) ($sc->monto_personalizado ?? $sc->cuota?->monto ?? 0), 2) }})
                                        </option>
                                    @endforeach
                                @endif
                            </select>
                            @error('id_socio_cuota') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Input Monto --}}
                    @if (in_array($tipo_tarea, [
                        \App\Models\TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
                        \App\Models\TareaProgramada::TIPO_ACTUALIZAR_CUOTA,
                        \App\Models\TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA,
                        \App\Models\TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA,
                    ]))
                        <div>
                            <label for="nuevo_monto" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                {{ $tipo_tarea === \App\Models\TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA ? 'Monto Personalizado (Opcional)' : 'Nuevo Monto ($) *' }}
                            </label>
                            <input type="number" step="0.01" id="nuevo_monto" wire:model="nuevo_monto" placeholder="0.00"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                            @error('nuevo_monto') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Locker Disponible (Asignación Cuota Fija) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA)
                        <div>
                            <label for="id_locker" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Locker Disponible (Opcional)
                            </label>
                            <select id="id_locker" wire:model="id_locker"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="">Sin casillero (No aplica)</option>
                                @foreach ($this->lockersDisponibles as $locker)
                                    <option value="{{ $locker->id_locker }}">
                                        {{ $locker->seccion }} - #{{ $locker->numero }} (ID {{ $locker->id_locker }})
                                    </option>
                                @endforeach
                            </select>
                            @error('id_locker') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Texto Concepto y Posición (Actualizar Cuota Personalizada) --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA)
                        <div>
                            <label for="texto_concepto" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Texto de Concepto Personalizado
                            </label>
                            <input type="text" id="texto_concepto" wire:model="texto_concepto" placeholder="Ej. Descuento familiar"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                            @error('texto_concepto') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                        <div>
                            <label for="posicion_texto" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Posición del Texto <span class="text-red-500">*</span>
                            </label>
                            <select id="posicion_texto" wire:model="posicion_texto"
                                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                                <option value="izquierda">Izquierda</option>
                                <option value="derecha">Derecha</option>
                            </select>
                            @error('posicion_texto') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                        </div>
                    @endif

                    {{-- Input Conmutación de Firma --}}
                    @if ($tipo_tarea === \App\Models\TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA)
                        <div>
                            <label class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                                Estado de Firma a Aplicar <span class="text-red-500">*</span>
                            </label>
                            <div class="flex items-center mt-3 gap-4">
                                <label class="inline-flex items-center cursor-pointer">
                                    <input type="radio" value="1" wire:model="habilitar_firma" class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 focus:ring-blue-500 dark:focus:ring-blue-600 dark:ring-offset-gray-800 focus:ring-2 dark:bg-gray-700 dark:border-gray-600">
                                    <span class="ms-2 text-sm font-medium text-green-600 dark:text-green-400 font-bold">Habilitar Firma (1)</span>
                                </label>
                                <label class="inline-flex items-center cursor-pointer">
                                    <input type="radio" value="0" wire:model="habilitar_firma" class="w-4 h-4 text-red-600 bg-gray-100 border-gray-300 focus:ring-red-500 dark:focus:ring-red-600 dark:ring-offset-gray-800 focus:ring-2 dark:bg-gray-700 dark:border-gray-600">
                                    <span class="ms-2 text-sm font-medium text-red-600 dark:text-red-400 font-bold">Deshabilitar Firma (0)</span>
                                </label>
                            </div>
                        </div>
                    @endif

                    {{-- Motivo general (opcional) --}}
                    <div>
                        <label for="motivo" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                            Motivo / Observaciones
                        </label>
                        <input type="text" id="motivo" wire:model="motivo" placeholder="Motivo administrativo"
                            class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white" />
                        @error('motivo') <span class="text-xs text-red-600">{{ $message }}</span> @enderror
                    </div>
                </div>
            </div>

            {{-- Botón Enviar --}}
            @php
                $bloquearBajaUnicaMembresia = $tipo_tarea === \App\Models\TareaProgramada::TIPO_BAJA_MEMBRESIA
                    && $id_socio
                    && $this->socioSeleccionado
                    && $this->membresiasSocio->count() < 2;
                $bloquearCapacidadIntegrantes = $tipo_tarea === \App\Models\TareaProgramada::TIPO_REACTIVACION_INTEGRANTE
                    && $this->advertenciaCapacidadIntegrantes !== null;
            @endphp
            <div class="flex justify-end gap-2">
                <button type="button" wire:click="resetCampos(true)"
                    class="text-gray-900 bg-white border border-gray-300 focus:outline-none hover:bg-gray-100 focus:ring-4 focus:ring-gray-100 font-medium rounded-lg text-sm px-5 py-2.5 dark:bg-gray-800 dark:text-white dark:border-gray-600 dark:hover:bg-gray-700 dark:hover:border-gray-600 dark:focus:ring-gray-700">
                    Limpiar
                </button>
                <button type="submit" wire:loading.attr="disabled" @if($bloquearBajaUnicaMembresia || $bloquearCapacidadIntegrantes) disabled @endif
                    class="text-white bg-blue-700 hover:bg-blue-800 focus:ring-4 focus:ring-blue-300 font-medium rounded-lg text-sm px-5 py-2.5 dark:bg-blue-600 dark:hover:bg-blue-700 focus:outline-none dark:focus:ring-blue-800 disabled:opacity-50 disabled:cursor-not-allowed">
                    <span wire:loading.remove>Agendar Tarea</span>
                    <span wire:loading>Agendando...</span>
                </button>
            </div>
        </form>
    </div>

    {{-- BARRA DE BÚSQUEDA Y FILTROS DE MONITOREO --}}
    <div class="flex flex-col md:flex-row gap-4 mb-4 items-center justify-between">
        {{-- Buscador --}}
        <div class="w-full md:w-96">
            <div class="relative">
                <div class="absolute inset-y-0 start-0 flex items-center ps-3 pointer-events-none">
                    <svg class="w-4 h-4 text-gray-500 dark:text-gray-400" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 20">
                        <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m19 19-4-4m0-7A7 7 0 1 1 1 8a7 7 0 0 1 14 0Z" />
                    </svg>
                </div>
                <input wire:model.live.debounce.300ms="search" type="search"
                    class="block w-full p-2.5 ps-10 text-sm text-gray-900 border border-gray-300 rounded-lg bg-gray-50 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white"
                    placeholder="Buscar por ID, tipo o contenido..." />
            </div>
        </div>

        {{-- Filtros Dropdowns --}}
        <div class="flex flex-wrap gap-2 w-full md:w-auto items-center">
            {{-- Filtro Momento --}}
            <select wire:model.live="filtro_momento"
                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                <option value="TODOS">Todos los Momentos</option>
                <option value="{{ \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION }}">Pre-Facturación</option>
                <option value="{{ \App\Models\TareaProgramada::MOMENTO_FUERA_CICLO }}">Fuera de Ciclo</option>
            </select>

            {{-- Filtro Estado --}}
            <select wire:model.live="filtro_estado"
                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                <option value="TODOS">Todos los Estados</option>
                <option value="{{ \App\Models\TareaProgramada::ESTADO_PENDIENTE }}">Pendientes</option>
                <option value="{{ \App\Models\TareaProgramada::ESTADO_EN_PROCESO }}">En Proceso</option>
                <option value="{{ \App\Models\TareaProgramada::ESTADO_EJECUTADA }}">Ejecutadas</option>
                <option value="{{ \App\Models\TareaProgramada::ESTADO_FALLIDA }}">Fallidas</option>
                <option value="{{ \App\Models\TareaProgramada::ESTADO_CANCELADA }}">Canceladas</option>
            </select>
        </div>
    </div>

    {{-- TABLA DE MONITOREO DE TAREAS PROGRAMADAS --}}
    <div class="relative overflow-x-auto shadow-md sm:rounded-lg">
        <table class="w-full text-sm text-left rtl:text-right text-gray-500 dark:text-gray-400">
            <thead class="text-xs text-gray-700 uppercase bg-gray-50 dark:bg-gray-700 dark:text-gray-400">
                <tr>
                    <th scope="col" class="px-4 py-3">ID</th>
                    <th scope="col" class="px-4 py-3">Momento</th>
                    <th scope="col" class="px-4 py-3">Tipo de Tarea</th>
                    <th scope="col" class="px-4 py-3">Parámetros / Payload</th>
                    <th scope="col" class="px-4 py-3">Programada Para</th>
                    <th scope="col" class="px-4 py-3">Estado</th>
                    <th scope="col" class="px-4 py-3">Creado Por</th>
                    <th scope="col" class="px-4 py-3 text-center">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->tareas as $tarea)
                    <tr wire:key="tarea-{{ $tarea->id }}"
                        class="odd:bg-white odd:dark:bg-gray-900 even:bg-gray-50 even:dark:bg-gray-800 border-b dark:border-gray-700">
                        {{-- ID --}}
                        <td class="px-4 py-3 font-semibold text-gray-900 dark:text-white">
                            #{{ $tarea->id }}
                        </td>

                        {{-- Momento --}}
                        <td class="px-4 py-3 whitespace-nowrap">
                            @if ($tarea->momento_ejecucion === \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION)
                                <span class="bg-purple-100 text-purple-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-purple-900 dark:text-purple-300">
                                    Pre-Facturación
                                </span>
                            @else
                                <span class="bg-blue-100 text-blue-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-blue-900 dark:text-blue-300">
                                    Fuera de Ciclo
                                </span>
                            @endif
                        </td>

                        {{-- Tipo de Tarea --}}
                        <td class="px-4 py-3 font-medium text-gray-900 dark:text-white whitespace-nowrap">
                            {{ $tarea->tipo_tarea }}
                        </td>

                        {{-- Parámetros / Payload Resumen --}}
                        <td class="px-4 py-3 text-xs max-w-xs truncate">
                            @if (!empty($tarea->payload))
                                <span class="font-mono bg-gray-100 dark:bg-gray-700 px-2 py-1 rounded">
                                    @foreach ($tarea->payload as $k => $v)
                                        @if ($k !== 'actor')
                                            @if (is_array($v) && !empty($v))
                                                <strong>{{ $k }}:</strong> [{{ implode(', ', array_map(fn($item) => is_scalar($item) ? $item : json_encode($item), $v)) }}]
                                            @elseif (!is_array($v) && $v !== null && $v !== '')
                                                <strong>{{ $k }}:</strong> {{ $v }}
                                            @endif
                                        @endif
                                    @endforeach
                                </span>
                            @else
                                <span class="text-gray-400">Sin parámetros</span>
                            @endif
                        </td>

                        {{-- Fecha Programada --}}
                        <td class="px-4 py-3 whitespace-nowrap text-xs">
                            @if ($tarea->momento_ejecucion === \App\Models\TareaProgramada::MOMENTO_PRE_FACTURACION)
                                @if ($tarea->fecha_programada)
                                    <span class="inline-flex items-center px-2 py-0.5 rounded text-xs font-semibold bg-indigo-50 text-indigo-700 border border-indigo-200 dark:bg-indigo-900/40 dark:text-indigo-300 dark:border-indigo-700">
                                        Ciclo {{ $tarea->fecha_programada->format('m/Y') }}
                                    </span>
                                @else
                                    <span class="italic text-gray-500">Próximo Corte</span>
                                @endif
                            @elseif ($tarea->fecha_programada)
                                {{ $tarea->fecha_programada->format('d/m/Y H:i') }}
                            @else
                                <span class="italic text-gray-500">Inmediata</span>
                            @endif
                        </td>

                        {{-- Estado (Badge con colores Flowbite) --}}
                        <td class="px-4 py-3 whitespace-nowrap">
                            @switch($tarea->estado)
                                @case(\App\Models\TareaProgramada::ESTADO_PENDIENTE)
                                    <span class="bg-yellow-100 text-yellow-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-yellow-900 dark:text-yellow-300">
                                        Pendiente
                                    </span>
                                    @break
                                @case(\App\Models\TareaProgramada::ESTADO_EN_PROCESO)
                                    <span class="bg-indigo-100 text-indigo-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-indigo-900 dark:text-indigo-300 animate-pulse">
                                        En Proceso
                                    </span>
                                    @break
                                @case(\App\Models\TareaProgramada::ESTADO_EJECUTADA)
                                    <span class="bg-green-100 text-green-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-green-900 dark:text-green-300">
                                        Ejecutada
                                    </span>
                                    @break
                                @case(\App\Models\TareaProgramada::ESTADO_FALLIDA)
                                    <span class="bg-red-100 text-red-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-red-900 dark:text-red-300">
                                        Fallida ({{ $tarea->intentos }})
                                    </span>
                                    @break
                                @case(\App\Models\TareaProgramada::ESTADO_CANCELADA)
                                    <span class="bg-gray-100 text-gray-800 text-xs font-medium px-2.5 py-0.5 rounded dark:bg-gray-700 dark:text-gray-300">
                                        Cancelada
                                    </span>
                                    @break
                            @endswitch
                        </td>

                        {{-- Creado Por / Fecha --}}
                        <td class="px-4 py-3 text-xs whitespace-nowrap">
                            <div>{{ $tarea->usuarioCreador?->name ?? 'Sistema' }}</div>
                            <div class="text-gray-400">{{ $tarea->created_at?->format('d/m/Y H:i') }}</div>
                        </td>

                        {{-- Acciones --}}
                        <td class="px-4 py-3 text-center whitespace-nowrap">
                            <div class="inline-flex items-center gap-1">
                                {{-- Ver Detalles / Diagnóstico --}}
                                <button type="button" wire:click="verDetalles({{ $tarea->id }})" title="Ver detalles y diagnóstico"
                                    class="text-blue-700 hover:text-white border border-blue-700 hover:bg-blue-800 focus:ring-4 focus:outline-none focus:ring-blue-300 font-medium rounded-lg text-xs p-2 text-center dark:border-blue-500 dark:text-blue-500 dark:hover:text-white dark:hover:bg-blue-500 dark:focus:ring-blue-800">
                                    <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 20 14">
                                        <g stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2">
                                            <path d="M10 10a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z"/>
                                            <path d="M10 13c4.97 0 9-2.686 9-6s-4.03-6-9-6-9 2.686-9 6 4.03 6 9 6Z"/>
                                        </g>
                                    </svg>
                                    <span class="sr-only">Detalles</span>
                                </button>

                                {{-- Cancelar (Si está pendiente) --}}
                                @if ($tarea->estado === \App\Models\TareaProgramada::ESTADO_PENDIENTE)
                                    <button type="button" wire:click="cancelar({{ $tarea->id }})"
                                        wire:confirm="¿Está seguro de que desea cancelar la tarea #{{ $tarea->id }}?" title="Cancelar tarea"
                                        class="text-red-700 hover:text-white border border-red-700 hover:bg-red-800 focus:ring-4 focus:outline-none focus:ring-red-300 font-medium rounded-lg text-xs p-2 text-center dark:border-red-500 dark:text-red-500 dark:hover:text-white dark:hover:bg-red-600 dark:focus:ring-red-900">
                                        <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 14 14">
                                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="m1 1 6 6m0 0 6 6M7 7l6-6M7 7l-6 6"/>
                                        </svg>
                                        <span class="sr-only">Cancelar</span>
                                    </button>

                                    {{-- Ejecutar Inmediatamente (Para pruebas/adelanto) --}}
                                    @if ($tarea->momento_ejecucion === \App\Models\TareaProgramada::MOMENTO_FUERA_CICLO)
                                        <button type="button" wire:click="ejecutarAhora({{ $tarea->id }})"
                                            wire:confirm="¿Desea forzar la ejecución inmediata de la tarea #{{ $tarea->id }}?" title="Ejecutar ahora"
                                            class="text-green-700 hover:text-white border border-green-700 hover:bg-green-800 focus:ring-4 focus:outline-none focus:ring-green-300 font-medium rounded-lg text-xs p-2 text-center dark:border-green-500 dark:text-green-500 dark:hover:text-white dark:hover:bg-green-600 dark:focus:ring-green-800">
                                            <svg class="w-4 h-4" aria-hidden="true" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 16 18">
                                                <path d="M1 2.828c0-1.571 1.705-2.549 3.064-1.761l10.874 6.273c1.355.782 1.355 2.74 0 3.522L4.064 17.135C2.705 17.923 1 16.945 1 15.374V2.828Z"/>
                                            </svg>
                                            <span class="sr-only">Ejecutar</span>
                                        </button>
                                    @endif
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="8" class="px-6 py-8 text-center text-gray-500 dark:text-gray-400">
                            No se encontraron tareas programadas que coincidan con los filtros.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
        <div class="p-4">
            {{ $this->tareas->links() }}
        </div>
    </div>

    {{-- MODAL DE DIAGNÓSTICO Y DETALLES DE LA TAREA --}}
    <x-modal name="modalDetalleTarea" title="Detalle y Diagnóstico de Tarea #{{ $detalle_tarea_id }}">
        <x-slot name="body">
            @if ($detalle_tarea_data)
                <div class="space-y-4 text-sm text-gray-700 dark:text-gray-300">
                    <div class="grid grid-cols-2 gap-4">
                        <div><strong>Tipo de Tarea:</strong> {{ $detalle_tarea_data['tipo_tarea'] }}</div>
                        <div><strong>Momento:</strong> {{ $detalle_tarea_data['momento'] }}</div>
                        <div><strong>Estado:</strong> {{ $detalle_tarea_data['estado'] }}</div>
                        <div><strong>Intentos:</strong> {{ $detalle_tarea_data['intentos'] }}</div>
                        <div><strong>Programada Para:</strong> {{ $detalle_tarea_data['fecha_programada'] }}</div>
                        <div><strong>Creada Por:</strong> {{ $detalle_tarea_data['creado_por'] }} ({{ $detalle_tarea_data['created_at'] }})</div>
                    </div>

                    <div>
                        <strong class="block mb-1 text-gray-900 dark:text-white">Payload de Entrada:</strong>
                        <pre class="p-3 bg-gray-100 dark:bg-gray-900 rounded-lg text-xs overflow-x-auto text-gray-800 dark:text-gray-200">{{ json_encode($detalle_tarea_data['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                    </div>

                    @if (!empty($detalle_tarea_data['resultado']))
                        <div>
                            <strong class="block mb-1 text-gray-900 dark:text-white">Resultado / Diagnóstico de Ejecución:</strong>
                            <pre class="p-3 bg-gray-100 dark:bg-gray-900 rounded-lg text-xs overflow-x-auto text-gray-800 dark:text-gray-200">{{ json_encode($detalle_tarea_data['resultado'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
                        </div>
                    @endif
                </div>
            @endif
        </x-slot>
    </x-modal>
</div>
