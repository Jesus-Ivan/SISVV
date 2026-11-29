<x-app-layout>
    {{-- Sub barra de navegacion --}}
    <x-slot name="header">
        @include('sistemas.nav')
    </x-slot>

    <div>
        <livewire:sistemas.recepcion.tareas-programadas />
    </div>
</x-app-layout>
