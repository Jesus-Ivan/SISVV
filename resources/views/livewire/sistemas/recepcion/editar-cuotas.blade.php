<div class="space-y-3">
    {{-- DESCRIPCIÓN --}}
    <p class="text-xs text-gray-500 dark:text-gray-400">
        Asigna un precio personalizado o texto de concepto a cada cuota del socio. Si el precio se deja vacío, se aplicará el precio base del catálogo.
    </p>

    @if ($mensajeSuccess)
        <div class="p-3 text-xs text-green-800 rounded-lg bg-green-50 border border-green-200 dark:bg-green-900/30 dark:text-green-300 dark:border-green-800"
            role="alert">
            {{ $mensajeSuccess }}
        </div>
    @endif
    @if ($mensajeError)
        <div class="p-3 text-xs text-red-800 rounded-lg bg-red-50 border border-red-200 dark:bg-red-900/30 dark:text-red-300 dark:border-red-800"
            role="alert">
            {{ $mensajeError }}
        </div>
    @endif

    {{-- TABLA DE CUOTAS --}}
    <div class="relative overflow-x-auto border border-gray-200 dark:border-gray-700 rounded-lg">
        <table class="w-full text-xs text-left text-gray-500 dark:text-gray-400">
            <thead class="text-[11px] text-gray-700 uppercase bg-gray-50 dark:bg-gray-700 dark:text-gray-300">
                <tr>
                    <th class="px-2.5 py-2.5">Cuota</th>
                    <th class="px-2.5 py-2.5">Tipo</th>
                    <th class="px-2.5 py-2.5 text-right whitespace-nowrap">Precio base</th>
                    <th class="px-2.5 py-2.5 text-center w-36">Precio personalizado</th>
                    <th class="px-2.5 py-2.5 w-56">Concatenar texto</th>
                    <th class="px-2.5 py-2.5 text-center w-20">Acciones</th>
                </tr>
            </thead>
            <tbody>
                @forelse($cuotas as $index => $cuota)
                    <tr wire:key="cuota-{{ $cuota['id'] }}"
                        class="bg-white border-b dark:bg-gray-800 dark:border-gray-700 hover:bg-gray-50 dark:hover:bg-gray-700/50">
                        <td class="px-2.5 py-2 font-medium text-gray-900 dark:text-white">
                            {{ $cuota['descripcion'] }}
                        </td>
                        <td class="px-2.5 py-2 whitespace-nowrap">{{ $cuota['tipo'] }}</td>
                        <td class="px-2.5 py-2 text-right whitespace-nowrap">${{ number_format((float) $cuota['monto_base'], 2) }}</td>
                        <td class="px-2.5 py-2">
                            <div class="flex items-center gap-1">
                                <span class="text-gray-500">$</span>
                                <input type="number" min="0" step="0.01"
                                    wire:model="cuotas.{{ $index }}.monto_personalizado"
                                    placeholder="{{ number_format((float) $cuota['monto_base'], 2) }}"
                                    class="w-full text-xs text-right border border-gray-300 rounded-lg p-1.5 bg-gray-50 text-gray-900 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white
                                        {{ !is_null($cuota['monto_personalizado']) && $cuota['monto_personalizado'] !== '' ? 'border-purple-400 bg-purple-50 dark:bg-purple-900/20' : '' }}" />
                            </div>
                            @error("cuotas.{$index}.monto_personalizado")
                                <p class="text-[11px] text-red-500 mt-1">{{ $message }}</p>
                            @enderror
                        </td>
                        {{-- Texto en concepto --}}
                        <td class="px-2.5 py-2">
                            <div class="flex flex-col gap-1">
                                <input type="text" maxlength="100"
                                    wire:model.live.debounce.300ms="cuotas.{{ $index }}.texto_concepto"
                                    placeholder="Texto opcional..."
                                    class="w-full text-xs border border-gray-300 rounded-lg p-1.5 bg-gray-50 text-gray-900 focus:ring-blue-500 focus:border-blue-500 dark:bg-gray-700 dark:border-gray-600 dark:text-white {{ !empty($cuota['texto_concepto']) ? 'border-blue-400 bg-blue-50 dark:bg-blue-900/20' : '' }}" />
                                @if (!empty($cuota['texto_concepto']))
                                    <div class="flex rounded overflow-hidden border border-gray-300 dark:border-gray-600 w-fit text-[11px] font-medium">
                                        <button type="button"
                                            wire:click="$set('cuotas.{{ $index }}.posicion_texto', 'izquierda')"
                                            class="{{ ($cuota['posicion_texto'] ?? 'izquierda') === 'izquierda' ? 'bg-blue-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-100 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600' }} px-2 py-0.5 transition-colors">
                                            ← Izq
                                        </button>
                                        <button type="button"
                                            wire:click="$set('cuotas.{{ $index }}.posicion_texto', 'derecha')"
                                            class="{{ ($cuota['posicion_texto'] ?? 'izquierda') === 'derecha' ? 'bg-blue-600 text-white' : 'bg-white text-gray-700 hover:bg-gray-100 dark:bg-gray-700 dark:text-gray-300 dark:hover:bg-gray-600' }} px-2 py-0.5 transition-colors">
                                            Der →
                                        </button>
                                    </div>
                                    <p class="text-[11px] text-gray-400 dark:text-gray-500 italic truncate max-w-[13rem]">
                                        @if (($cuota['posicion_texto'] ?? 'izquierda') === 'izquierda')
                                            {{ $cuota['texto_concepto'] }} {{ $cuota['descripcion'] }} MES-YYYY
                                        @else
                                            {{ $cuota['descripcion'] }} MES-YYYY {{ $cuota['texto_concepto'] }}
                                        @endif
                                    </p>
                                @endif
                                @error("cuotas.{$index}.texto_concepto")
                                    <p class="text-[11px] text-red-500">{{ $message }}</p>
                                @enderror
                            </div>
                        </td>
                        {{-- Acciones --}}
                        <td class="px-2.5 py-2 text-center">
                            <div class="flex flex-col gap-1 items-center">
                                @if (!is_null($cuota['monto_personalizado']) && $cuota['monto_personalizado'] !== '')
                                    <button type="button" wire:click="limpiar({{ $index }})"
                                        title="Quitar precio personalizado"
                                        class="text-[11px] text-gray-600 border border-gray-400 hover:bg-gray-100 hover:text-gray-800 font-medium rounded px-2 py-0.5 dark:border-gray-500 dark:text-gray-300 dark:hover:bg-gray-700">
                                        Limpiar $
                                    </button>
                                @endif
                                @if (!empty($cuota['texto_concepto']))
                                    <button type="button" wire:click="limpiarTexto({{ $index }})"
                                        title="Quitar texto del concepto"
                                        class="text-[11px] text-gray-600 border border-gray-400 hover:bg-gray-100 hover:text-gray-800 font-medium rounded px-2 py-0.5 dark:border-gray-500 dark:text-gray-300 dark:hover:bg-gray-700">
                                        Limpiar T
                                    </button>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="px-4 py-6 text-center text-gray-400">
                            Este socio no tiene cuotas asignadas.
                        </td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{-- BOTÓN GUARDAR --}}
    @if (count($cuotas) > 0)
        <div class="flex justify-end">
            <button type="button" wire:click="guardar" wire:loading.attr="disabled"
                class="inline-flex items-center text-white bg-blue-700 hover:bg-blue-800 focus:ring-4 focus:ring-blue-300 font-semibold rounded-lg text-xs px-4 py-2 dark:bg-blue-600 dark:hover:bg-blue-700 focus:outline-none dark:focus:ring-blue-800">
                <svg wire:loading.remove wire:target="guardar" class="w-4 h-4 me-1.5" xmlns="http://www.w3.org/2000/svg"
                    fill="currentColor" viewBox="0 0 24 24">
                    <path fill-rule="evenodd"
                        d="M2 12C2 6.477 6.477 2 12 2s10 4.477 10 10-4.477 10-10 10S2 17.523 2 12Zm13.707-1.293a1 1 0 0 0-1.414-1.414L11 12.586l-1.793-1.793a1 1 0 0 0-1.414 1.414l2.5 2.5a1 1 0 0 0 1.414 0l4-4Z"
                        clip-rule="evenodd" />
                </svg>
                <div wire:loading wire:target="guardar" class="me-1.5">
                    @include('livewire.utils.loading', ['w' => 4, 'h' => 4])
                </div>
                Guardar cuotas
            </button>
        </div>
    @endif
</div>
