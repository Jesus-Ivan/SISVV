<x-app-layout>
    {{-- Sub barra de navegacion --}}
    <x-slot name="header">
        @include('sistemas.nav')
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8">
        <div class="flex items-center justify-between mb-4 px-4 sm:px-0">
            <div>
                <h2 class="text-2xl font-bold text-gray-900 dark:text-white">
                    Administración de Puntos de Venta
                </h2>
                <p class="text-sm text-gray-600 dark:text-gray-400">
                    Crea y gestiona los puntos de venta, sus bodegas asociadas y configuración de comandas.
                </p>
            </div>
        </div>

        <div class="bg-white dark:bg-gray-800 overflow-hidden shadow-sm sm:rounded-lg">
            <livewire:sistemas.puntos-venta.principal />
        </div>
    </div>
</x-app-layout>

