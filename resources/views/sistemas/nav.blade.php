<nav class="bg-white border-gray-200 dark:bg-gray-900 dark:border-gray-700">
    <div class="max-w-screen-xl flex flex-wrap items-center justify-between mx-auto">
        <div class="hidden w-full md:block md:w-auto" id="navbar-dropdown">
            <ul
                class="flex flex-col font-medium p-4 md:p-0 mt-4 border border-gray-100 rounded-lg bg-gray-50 md:space-x-8 rtl:space-x-reverse md:flex-row md:mt-0 md:border-0 md:bg-white dark:bg-gray-800 md:dark:bg-gray-900 dark:border-gray-700">
                {{-- PUNTOS DE VENTA --}}
                <li>
                    <button id="pv" data-dropdown-toggle="dropdownPv"
                        class="flex items-center justify-between w-full py-2 px-3 text-gray-900 rounded hover:bg-gray-100 md:hover:bg-transparent md:border-0 md:hover:text-blue-700 md:p-0 md:w-auto dark:text-white md:dark:hover:text-blue-500 dark:focus:text-white dark:border-gray-700 dark:hover:bg-gray-700 md:dark:hover:bg-transparent">Puntos
                        De Venta
                        <svg class="w-2.5 h-2.5 ms-2.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                            fill="none" viewBox="0 0 10 6">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="m1 1 4 4 4-4" />
                        </svg>
                    </button>
                    <!-- Dropdown menu -->
                    <div id="dropdownPv"
                        class="z-10 hidden font-normal bg-white divide-y divide-gray-100 rounded-lg shadow w-44 dark:bg-gray-700 dark:divide-gray-600">
                        <ul class="py-2 text-sm text-gray-700 dark:text-gray-400" aria-labelledby="dropdownLargeButton">
                            {{-- ADMINISTRAR PUNTOS DE VENTA --}}
                            <li>
                                <a href="{{ route('sistemas.puntos-venta') }}"
                                    class="block px-4 py-2 font-semibold text-blue-600 hover:bg-gray-100 dark:hover:bg-gray-600 dark:text-blue-400">
                                    Administrar Puntos</a>
                            </li>
                            {{-- NOTAS DE VENTA --}}
                            <li>
                                <a href="{{ route('sistemas.pv.notas') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">
                                    Notas de venta</a>
                            </li>
                            {{-- REPORTE DE PRODUCTOS VENDIDOS --}}
                            <li>
                                <a href="{{ route('sistemas.pv.prod-vendidos') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">
                                    Rep.Prod.Vendidos</a>
                            </li>
                            {{-- LLENAR TABLA ZONA IMPRESION --}}
                            <li>
                                <a href="{{ route('sistemas.pv.zonas-impresion') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">
                                    Zonas de impresion</a>
                            </li>
                            {{-- CONSULTAR CORTES --}}
                            <li>
                                <a href="{{ route('sistemas.pv.consultar-cortes') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">
                                    Consultar Cortes</a>
                            </li>
                        </ul>
                    </div>
                </li>
                {{-- RECEPCION --}}
                <li>
                    <button id="recepcion" data-dropdown-toggle="dropdownRecepcion"
                        class="flex items-center justify-between w-full py-2 px-3 text-gray-900 rounded hover:bg-gray-100 md:hover:bg-transparent md:border-0 md:hover:text-blue-700 md:p-0 md:w-auto dark:text-white md:dark:hover:text-blue-500 dark:focus:text-white dark:border-gray-700 dark:hover:bg-gray-700 md:dark:hover:bg-transparent">Recepción
                        <svg class="w-2.5 h-2.5 ms-2.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                            fill="none" viewBox="0 0 10 6">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                                d="m1 1 4 4 4-4" />
                        </svg>
                    </button>
                    <!-- Dropdown menu -->
                    <div id="dropdownRecepcion"
                        class="z-10 hidden font-normal bg-white divide-y divide-gray-100 rounded-lg shadow w-44 dark:bg-gray-700 dark:divide-gray-600">
                        <ul class="py-2 text-sm text-gray-700 dark:text-gray-400" aria-labelledby="dropdownLargeButton">
                            <li>
                                <a href="{{ route('sistemas.cuotas') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Cuotas</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.lista-socios') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Lista
                                    Socios</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.recepcion.tareas-programadas') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Tareas Programadas</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.cargoMensualidades') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Cargo
                                    de mensualidad</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.recargos') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Calcular
                                    recargos</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.cargoAnualidades') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Cargar
                                    anualidad</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.cargoDifConsumos') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">
                                    Cargar diferencias de consumo
                                </a>
                            </li>
                        </ul>
                    </div>
                </li>
                {{-- HERRAMIENTAS --}}
                <li>
                    <button id="herramientas" data-dropdown-toggle="dropdownHerramientas"
                        class="flex items-center justify-between w-full py-2 px-3 text-gray-900 rounded hover:bg-gray-100 md:hover:bg-transparent md:border-0 md:hover:text-blue-700 md:p-0 md:w-auto dark:text-white md:dark:hover:text-blue-500 dark:focus:text-white dark:border-gray-700 dark:hover:bg-gray-700 md:dark:hover:bg-transparent">Herramientas
                        <svg class="w-2.5 h-2.5 ms-2.5" aria-hidden="true" xmlns="http://www.w3.org/2000/svg"
                            fill="none" viewBox="0 0 10 6">
                            <path stroke="currentColor" stroke-linecap="round" stroke-linejoin="round"
                                stroke-width="2" d="m1 1 4 4 4-4" />
                        </svg>
                    </button>
                    <!-- Dropdown menu -->
                    <div id="dropdownHerramientas"
                        class="z-10 hidden font-normal bg-white divide-y divide-gray-100 rounded-lg shadow w-44 dark:bg-gray-700 dark:divide-gray-600">
                        <ul class="py-2 text-sm text-gray-700 dark:text-gray-400"
                            aria-labelledby="dropdownLargeButton">
                            <li>
                                <a href="{{ route('sistemas.registros') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Registros</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.reportes') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Reportes</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.portico') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Sincronizar Portico</a>
                            </li>
                            <li>
                                <a href="{{ route('sistemas.manual') }}"
                                    class="block px-4 py-2 hover:bg-gray-100 dark:hover:bg-gray-600 dark:hover:text-white">Manual de Usuario</a>
                            </li>
                        </ul>
                    </div>
                </li>
                {{-- USUARIOS Y PERMISOS --}}
                <li>
                    <a href="{{ route('sistemas.usuarios') }}"
                        class="flex items-center justify-between w-full py-2 px-3 text-gray-900 rounded hover:bg-gray-100 md:hover:bg-transparent md:border-0 md:hover:text-blue-700 md:p-0 md:w-auto dark:text-white md:dark:hover:text-blue-500 dark:focus:text-white dark:border-gray-700 dark:hover:bg-gray-700 md:dark:hover:bg-transparent">
                        Usuarios y Permisos
                    </a>
                </li>
            </ul>
        </div>
    </div>
</nav>
