<div @if($procesando) wire:poll.2s="consultarEstado" @endif class="bg-white dark:bg-gray-800 shadow-md sm:rounded-lg p-6">
    {{-- Encabezado --}}
    <div class="border-b border-gray-200 dark:border-gray-700 pb-4 mb-6 flex flex-col md:flex-row md:items-center md:justify-between gap-4">
        <div>
            <h3 class="text-2xl font-bold text-gray-900 dark:text-white flex items-center gap-2">
                <svg class="w-7 h-7 text-blue-600 dark:text-blue-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                </svg>
                Facturación Mensual
            </h3>
            <p class="text-sm text-gray-500 dark:text-gray-400 mt-1">
                Generación automática de cuotas fijas, membresías y cargos recurrentes para todos los socios activos.
            </p>
        </div>

        <div class="flex items-center gap-2">
            <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-medium {{ $procesando ? 'bg-amber-100 text-amber-800 dark:bg-amber-900 dark:text-amber-300 animate-pulse' : ($estado === 'completado' ? 'bg-green-100 text-green-800 dark:bg-green-900 dark:text-green-300' : 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-300') }}">
                <span class="w-2 h-2 me-1.5 rounded-full {{ $procesando ? 'bg-amber-500' : ($estado === 'completado' ? 'bg-green-500' : 'bg-gray-400') }}"></span>
                {{ $procesando ? 'En proceso' : ($estado === 'completado' ? 'Completado' : ($estado === 'error' ? 'Con incidencias' : 'Listo para iniciar')) }}
            </span>

            @if($estado && !$procesando)
                <button type="button" wire:click="reiniciar" class="text-xs text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-white underline">
                    Restablecer
                </button>
            @endif
        </div>
    </div>

    {{-- Formulario de Selección y Disparo --}}
    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 items-end mb-8">
        <div>
            <label for="fecha" class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">
                Fecha de Facturación
            </label>
            <input type="date" id="fecha" wire:model="fecha" @disabled($procesando)
                class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500 disabled:opacity-50 disabled:cursor-not-allowed" />
            @error('fecha')
                <p class="text-xs text-red-600 dark:text-red-400 mt-1">{{ $message }}</p>
            @enderror
        </div>

        <div class="md:col-span-2 flex items-center gap-3">
            <button type="button" wire:click="iniciarFacturacion" @disabled($procesando)
                class="inline-flex items-center justify-center text-white bg-blue-700 hover:bg-blue-800 focus:ring-4 focus:ring-blue-300 font-medium rounded-lg text-sm px-6 py-2.5 dark:bg-blue-600 dark:hover:bg-blue-700 focus:outline-none dark:focus:ring-blue-800 disabled:opacity-50 disabled:cursor-not-allowed transition duration-150">
                <svg wire:loading wire:target="iniciarFacturacion" class="animate-spin -ml-1 mr-3 h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                    <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                    <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                </svg>
                <span wire:loading.remove wire:target="iniciarFacturacion">
                    {{ $procesando ? 'Procesando en segundo plano...' : 'Iniciar Facturación Mensual' }}
                </span>
                <span wire:loading wire:target="iniciarFacturacion">Despachando...</span>
            </button>

            @if($procesando)
                <span class="text-xs text-gray-500 dark:text-gray-400 italic">
                    Cola 'sistemas' activa. Puedes navegar a otras pantallas sin interrumpir el proceso.
                </span>
            @endif
        </div>
    </div>

    {{-- Panel de Progreso y Métricas --}}
    @if($procesando || $estado)
        <div class="p-5 border border-gray-200 dark:border-gray-700 rounded-lg bg-gray-50 dark:bg-gray-900/60 mb-6 transition-all duration-300">
            <div class="flex items-center justify-between mb-2">
                <span class="text-sm font-semibold text-gray-800 dark:text-gray-200">
                    Progreso General
                </span>
                <span class="text-sm font-bold {{ $estado === 'completado' ? 'text-green-600 dark:text-green-400' : 'text-blue-600 dark:text-blue-400' }}">
                    {{ number_format($porcentaje, 1) }}%
                </span>
            </div>

            {{-- Barra de Progreso --}}
            <div class="w-full bg-gray-200 rounded-full h-3 dark:bg-gray-700 overflow-hidden mb-4">
                <div class="h-3 rounded-full transition-all duration-500 {{ $estado === 'completado' ? 'bg-green-600' : ($estado === 'error' ? 'bg-red-600' : 'bg-blue-600') }}"
                    style="width: {{ $porcentaje }}%"></div>
            </div>

            {{-- Métricas de la Ejecución --}}
            <div class="grid grid-cols-2 md:grid-cols-4 gap-4 text-center">
                <div class="p-3 bg-white dark:bg-gray-800 rounded border border-gray-200 dark:border-gray-700">
                    <span class="block text-xs text-gray-500 dark:text-gray-400 uppercase">Socios Procesados</span>
                    <span class="text-lg font-bold text-gray-900 dark:text-white">
                        {{ $procesados }} <span class="text-xs font-normal text-gray-500">/ {{ $total }}</span>
                    </span>
                </div>

                <div class="p-3 bg-white dark:bg-gray-800 rounded border border-gray-200 dark:border-gray-700">
                    <span class="block text-xs text-gray-500 dark:text-gray-400 uppercase">Cargos Generados</span>
                    <span class="text-lg font-bold text-blue-600 dark:text-blue-400">
                        {{ $cargosGenerados }}
                    </span>
                </div>

                <div class="p-3 bg-white dark:bg-gray-800 rounded border border-gray-200 dark:border-gray-700">
                    <span class="block text-xs text-gray-500 dark:text-gray-400 uppercase">Incidencias</span>
                    <span class="text-lg font-bold {{ count($errores) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-gray-700 dark:text-gray-300' }}">
                        {{ count($errores) }}
                    </span>
                </div>

                <div class="p-3 bg-white dark:bg-gray-800 rounded border border-gray-200 dark:border-gray-700">
                    <span class="block text-xs text-gray-500 dark:text-gray-400 uppercase">Estado</span>
                    <span class="text-sm font-semibold capitalize {{ $estado === 'completado' ? 'text-green-600 dark:text-green-400' : ($estado === 'error' ? 'text-red-600 dark:text-red-400' : 'text-blue-600 dark:text-blue-400') }}">
                        {{ $estado ?? 'Pendiente' }}
                    </span>
                </div>
            </div>

            @if($mensaje)
                <p class="text-xs text-gray-600 dark:text-gray-400 mt-3 flex items-center gap-1.5">
                    <svg class="w-4 h-4 text-blue-500" fill="currentColor" viewBox="0 0 20 20">
                        <path fill-rule="evenodd" d="M18 10a8 8 0 11-16 0 8 8 0 0116 0zm-7-4a1 1 0 11-2 0 1 1 0 012 0zM9 9a1 1 0 000 2v3a1 1 0 001 1h1a1 1 0 100-2v-3a1 1 0 00-1-1H9z" clip-rule="evenodd"></path>
                    </svg>
                    {{ $mensaje }}
                </p>
            @endif
        </div>
    @endif

    {{-- Alerta de Éxito --}}
    @if($estado === 'completado')
        <div class="p-4 mb-6 text-sm text-green-800 rounded-lg bg-green-50 dark:bg-gray-900 dark:text-green-400 border border-green-200 dark:border-green-800 flex items-start gap-3">
            <svg class="w-5 h-5 flex-shrink-0 text-green-600 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
            </svg>
            <div>
                <span class="font-bold">¡Facturación mensual completada con éxito!</span>
                <p class="text-xs mt-1">Se han generado y registrado {{ $cargosGenerados }} cargos en los estados de cuenta correspondientes.</p>
            </div>
        </div>
    @endif

    {{-- Lista de Errores / Incidencias --}}
    @if(!empty($errores))
        <div class="p-4 rounded-lg bg-amber-50 dark:bg-gray-900 border border-amber-200 dark:border-amber-800">
            <div class="flex items-center gap-2 mb-2 text-amber-800 dark:text-amber-300 font-semibold text-sm">
                <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 20 20">
                    <path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"></path>
                </svg>
                Incidencias reportadas durante el proceso ({{ count($errores) }})
            </div>
            <div class="max-h-48 overflow-y-auto font-mono text-xs text-amber-900 dark:text-amber-200 bg-amber-100/60 dark:bg-amber-950/40 p-3 rounded">
                <ul class="list-disc list-inside space-y-1">
                    @foreach($errores as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        </div>
    @endif
</div>
