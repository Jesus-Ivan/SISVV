<x-app-layout>
    {{-- Sub barra de navegacion --}}
    <x-slot name="header">
        @include('sistemas.nav')
    </x-slot>

    {{-- REPORTE DE VENTAS - PAGOS --}}
    <div class="p-2">
        <div class="flex items-center">
            <!-- TITULO -->
            <h4 class="text-2xl font-bold dark:text-white">Reporte de ventas - pagos</h4>
        </div>
        <form action="{{ route('sistemas.reportes.ventas') }}" method="POST" target="_blank">
            @csrf
            <div class="flex gap-4 items-end">
                <div class="max-w-sm">
                    <label for="type_file"
                        class="block mb-2 text-sm font-medium text-gray-900 dark:text-white">Seleccionar
                        tipo de archivo</label>
                    <select id="type_file" name="type_file"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-fit p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white dark:focus:ring-blue-500 dark:focus:border-blue-500">
                        <option value="PDF" selectd>PDF</option>
                        <option value="XLS">EXCEL</option>
                    </select>
                </div>
                <input class="h-fit" type="date" id="fechaInicio" name="fechaInicio">
                <input class="h-fit" type="date" id="fechaFin" name="fechaFin">
                <x-primary-button class="h-11" type="submit">Generar</x-primary-button>
            </div>
        </form>
        {{-- Linea divisora --}}
        <hr class="h-px my-1 bg-gray-300 border-0 dark:bg-gray-700">
    </div>
    {{-- REPORTE DE RECIBOS - DETALLES --}}
    <div class="p-2">
        <div class="flex items-center">
            <!-- TITULO -->
            <h4 class="text-2xl font-bold dark:text-white ">Reporte mensual de recibos - detalles</h4>
        </div>
        <form action="{{ route('sistemas.reportes.recibos') }}" method="POST" target="_blank">
            @csrf
            <input type="date" id="fechaInicio" name="fechaInicio">
            <input type="date" id="fechaFin" name="fechaFin">
            <x-primary-button class="h-11" type="submit">Generar</x-primary-button>
        </form>
        {{-- Linea divisora --}}
        <hr class="h-px my-1 bg-gray-300 border-0 dark:bg-gray-700">
    </div>
    {{-- REPORTE DE SOCIOS --}}
    <div class="p-2">
        <div class="flex items-center ">
            <!-- TITULO -->
            <h4 class="text-2xl font-bold dark:text-white ">Reporte mensual de SOCIOS</h4>
        </div>
        <form action="{{ route('sistemas.reportes.socios') }}" method="POST" target="_blank">
            <p>Este reporte muestra los socios actualizados, al momento de descargarlo.</p>
            @csrf
            <x-primary-button class="h-11" type="submit">Generar</x-primary-button>
        </form>
        {{-- Linea divisora --}}
        <hr class="h-px my-1 bg-gray-300 border-0 dark:bg-gray-700">
    </div>
    {{-- REPORTE FIRMAS --}}
    <div class="p-2">
        <form action="{{ route('sistemas.reportes.firmas') }}" method="POST" target="__blank">
            <div class="flex items-center">
                <!-- TITULO -->
                <h4 class="text-2xl font-bold dark:text-white">Reporte de Firmas x pagar</h4>
            </div>
            <p class="my-2">Genera reporte con todas las firmas pendientes de pagar hasta la fecha indicada</p>
            <p>NOTA: Por defecto aplica la exclusion de notas no vencidas del mes anterior; Segun los primeros 10 dias de cada fecha.</p>
            <div class="flex my-2">
                <div class="flex items-center h-5">
                    <input id="notasLimite" aria-describedby="notasLimite-text" type="checkbox" name="notasLimite"
                        class="w-4 h-4 text-blue-600 bg-gray-100 border-gray-300 rounded-sm focus:ring-blue-500 dark:focus:ring-blue-600 dark:ring-offset-gray-800 focus:ring-2 dark:bg-gray-700 dark:border-gray-600">
                </div>
                <div class="ms-2 text-sm">
                    <label for="notasLimite" class="font-medium text-gray-900 dark:text-gray-300">Incluir notas
                        limite</label>
                    <p id="notasLimite-text" class="text-xs font-normal text-gray-500 dark:text-gray-300">Incluye
                        todas las notas hasta la fecha seleccionada (no vencidas)</p>
                </div>
            </div>
            <input class="h-fit" type="date" id="fechaFin" name="fechaFin">
            @csrf
            <x-primary-button class="h-11 mx-2" type="submit">Generar</x-primary-button>
        </form>
        {{-- Linea divisora --}}
        <hr class="h-px my-1 bg-gray-300 border-0 dark:bg-gray-700">
    </div>

    {{-- REPORTE DE AUDITORIA DE MOVIMIENTOS --}}
    @php
        $categoriasAuditoria = \App\Models\MovimientoAuditoria::categorias();
        $departamentosAuditoria = \App\Models\MovimientoAuditoria::departamentos();
        $inicioMesDefault = now()->startOfMonth()->toDateString();
        $hoyDefault = now()->toDateString();
    @endphp
    <div class="p-2">
        <div class="flex items-center">
            <!-- TITULO -->
            <h4 class="text-2xl font-bold dark:text-white">Reporte de Auditoría de Movimientos</h4>
        </div>
        <p class="my-1 text-sm text-gray-600 dark:text-gray-300">
            Descarga en Excel (.xlsx) los registros de <code>movimientos_auditoria</code> separados en hojas por categoría (únicamente las categorías que cuenten con movimientos en el periodo).
        </p>

        @if (session('auditoria_warning'))
            <div class="my-2 p-3 text-sm text-amber-800 rounded-lg bg-amber-50 border border-amber-200 dark:bg-gray-800 dark:text-amber-300 dark:border-amber-700"
                role="alert">
                {{ session('auditoria_warning') }}
            </div>
        @endif

        @if ($errors->any())
            <div class="my-2 p-3 text-sm text-red-800 rounded-lg bg-red-50 border border-red-200 dark:bg-gray-800 dark:text-red-400 dark:border-red-700"
                role="alert">
                <ul class="list-disc list-inside">
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form action="{{ route('sistemas.reportes.auditoria') }}" method="POST" class="mt-3">
            @csrf
            <div class="flex flex-wrap gap-3 items-end">
                <div>
                    <label for="auditoria_fecha_inicio"
                        class="block mb-1 text-xs font-medium text-gray-900 dark:text-white">Fecha inicio</label>
                    <input type="date" id="auditoria_fecha_inicio" name="fechaInicio" required
                        value="{{ old('fechaInicio', $inicioMesDefault) }}"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                </div>

                <div>
                    <label for="auditoria_fecha_fin"
                        class="block mb-1 text-xs font-medium text-gray-900 dark:text-white">Fecha fin</label>
                    <input type="date" id="auditoria_fecha_fin" name="fechaFin" required
                        value="{{ old('fechaFin', $hoyDefault) }}"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                </div>

                <div class="min-w-64">
                    <label for="auditoria_filtro_tipo"
                        class="block mb-1 text-xs font-medium text-gray-900 dark:text-white">Categoría / Tipo de movimiento</label>
                    <select id="auditoria_filtro_tipo" name="filtroTipo"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="TODOS" @selected(old('filtroTipo', 'TODOS') === 'TODOS')>Todas las categorías</option>
                        <optgroup label="Por categoría completa">
                            @foreach ($categoriasAuditoria as $catKey => $catMeta)
                                <option value="CAT:{{ $catKey }}" @selected(old('filtroTipo') === "CAT:{$catKey}")>
                                    Categoría: {{ $catMeta['label'] }}
                                </option>
                            @endforeach
                        </optgroup>
                        @foreach ($categoriasAuditoria as $catMeta)
                            <optgroup label="{{ $catMeta['label'] }}">
                                @foreach ($catMeta['tipos'] as $tipoKey)
                                    <option value="TIPO:{{ $tipoKey }}" @selected(old('filtroTipo') === "TIPO:{$tipoKey}")>
                                        {{ \App\Models\MovimientoAuditoria::etiquetaTipo($tipoKey) }}
                                    </option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label for="auditoria_departamento"
                        class="block mb-1 text-xs font-medium text-gray-900 dark:text-white">Departamento</label>
                    <select id="auditoria_departamento" name="departamento"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:text-white">
                        <option value="TODOS" @selected(old('departamento', 'TODOS') === 'TODOS')>Todos</option>
                        @foreach ($departamentosAuditoria as $deptoKey => $deptoLabel)
                            <option value="{{ $deptoKey }}" @selected(old('departamento') === $deptoKey)>
                                {{ $deptoLabel }}
                            </option>
                        @endforeach
                    </select>
                </div>

                <div class="w-36">
                    <label for="auditoria_id_socio"
                        class="block mb-1 text-xs font-medium text-gray-900 dark:text-white"># Socio (opcional)</label>
                    <input type="number" id="auditoria_id_socio" name="idSocio" min="1" placeholder="Ej. 1024"
                        value="{{ old('idSocio') }}"
                        class="bg-gray-50 border border-gray-300 text-gray-900 text-sm rounded-lg focus:ring-blue-500 focus:border-blue-500 block w-full p-2.5 dark:bg-gray-700 dark:border-gray-600 dark:placeholder-gray-400 dark:text-white">
                </div>

                <x-primary-button class="h-11" type="submit">Generar Excel</x-primary-button>
            </div>
        </form>
        {{-- Linea divisora --}}
        <hr class="h-px my-2 bg-gray-300 border-0 dark:bg-gray-700">
    </div>
</x-app-layout>
