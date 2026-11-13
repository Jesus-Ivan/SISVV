<?php

namespace App\Livewire\Sistemas\Recepcion;

use App\Models\Cuota;
use App\Models\IntegrantesSocio;
use App\Models\Membresias;
use App\Models\Socio;
use App\Models\SocioCuota;
use App\Models\TareaProgramada;
use App\Services\TareaProgramadaService;
use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

class TareasProgramadas extends Component
{
    use WithPagination;

    // =========================================================================
    // Estado del Formulario de Programación
    // =========================================================================
    public string $momento_ejecucion = TareaProgramada::MOMENTO_PRE_FACTURACION;
    public string $tipo_tarea = TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO;
    public ?string $fecha_programada = null;
    public ?string $ciclo_facturacion = null;

    // Campos de Entrada Reactivos según Tipo de Tarea
    public ?int $id_socio = null;
    public ?string $motivo = null;
    public ?int $id_integrante = null;
    public ?string $clave_membresia = null;
    public ?string $clave_anterior = null;
    public ?string $nueva_clave = null;
    public ?int $id_cuota = null;
    public ?int $id_socio_cuota = null;
    public ?float $nuevo_monto = null;
    public ?string $texto_concepto = null;
    public string $posicion_texto = 'izquierda';
    public ?int $id_locker = null;
    public bool $habilitar_firma = true;

    // Búsqueda auxiliar para Socio en formulario
    public ?string $busqueda_socio = null;

    // =========================================================================
    // Estado de Filtros y Monitoreo de Tareas
    // =========================================================================
    public string $search = '';
    public string $filtro_estado = 'TODOS';
    public string $filtro_momento = 'TODOS';
    public int $perPage = 10;

    // Modal de diagnóstico / detalles
    public ?int $detalle_tarea_id = null;
    public ?array $detalle_tarea_data = null;

    // =========================================================================
    // Ciclos de Vida y Eventos Reactivos
    // =========================================================================
    public function mount(): void
    {
        $this->fecha_programada = now()->addHour()->format('Y-m-d\TH:i');
        $this->ciclo_facturacion = now()->format('Y-m');
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    public function updatingFiltroEstado(): void
    {
        $this->resetPage();
    }

    public function updatingFiltroMomento(): void
    {
        $this->resetPage();
    }

    public function updatedMomentoEjecucion(string $momento): void
    {
        // Al alternar momento, ajustar el tipo_tarea al primero válido de ese momento
        if ($momento === TareaProgramada::MOMENTO_FUERA_CICLO) {
            $this->tipo_tarea = TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA;
            if (!$this->fecha_programada) {
                $this->fecha_programada = now()->addHour()->format('Y-m-d\TH:i');
            }
        } else {
            $this->tipo_tarea = TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO;
            if (!$this->ciclo_facturacion) {
                $this->ciclo_facturacion = now()->format('Y-m');
            }
        }
    }

    // =========================================================================
    // Catálogos Computados
    // =========================================================================
    #[Computed]
    public function tiposTareaDisponibles(): array
    {
        if ($this->momento_ejecucion === TareaProgramada::MOMENTO_FUERA_CICLO) {
            return [
                TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA               => 'Habilitar / Deshabilitar Firma',
                TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA         => 'Actualizar Monto Cuota Catálogo',
                TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA => 'Actualizar Cuota Personalizada de Socio',
            ];
        }

        return [
            TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO     => 'Baja Temporal de Socio (CAN)',
            TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO   => 'Baja Definitiva de Socio (SoftDelete)',
            TareaProgramada::TIPO_REACTIVACION_SOCIO      => 'Reactivar Socio',
            TareaProgramada::TIPO_BAJA_INTEGRANTE         => 'Baja de Integrante',
            TareaProgramada::TIPO_REACTIVACION_INTEGRANTE => 'Reactivar Integrante',
            TareaProgramada::TIPO_CAMBIO_MEMBRESIA        => 'Cambio de Tipo de Membresía',
            TareaProgramada::TIPO_ASIGNACION_MEMBRESIA    => 'Asignar Membresía Adicional',
            TareaProgramada::TIPO_BAJA_MEMBRESIA          => 'Baja de Membresía Específica',
            TareaProgramada::TIPO_BAJA_CUOTA_FIJA         => 'Baja de Cuota Fija (Locker/Resguardo)',
            TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA   => 'Asignar Cuota Fija',
        ];
    }

    #[Computed]
    public function tareas()
    {
        return TareaProgramada::query()
            ->with('usuarioCreador')
            ->when($this->filtro_estado !== 'TODOS', fn($q) => $q->where('estado', $this->filtro_estado))
            ->when($this->filtro_momento !== 'TODOS', fn($q) => $q->where('momento_ejecucion', $this->filtro_momento))
            ->when($this->search !== '', function ($q) {
                $q->where(function ($sub) {
                    $sub->where('id', 'like', "%{$this->search}%")
                        ->orWhere('tipo_tarea', 'like', "%{$this->search}%")
                        ->orWhere('payload', 'like', "%{$this->search}%");
                });
            })
            ->orderBy('id', 'desc')
            ->paginate($this->perPage);
    }

    #[Computed]
    public function catalogoCuotas()
    {
        return Cuota::orderBy('descripcion')->get(['id', 'descripcion', 'monto']);
    }

    #[Computed]
    public function catalogoMembresias()
    {
        return Membresias::orderBy('descripcion')->get(['clave', 'descripcion']);
    }

    // =========================================================================
    // Acciones de Programación y Gestión
    // =========================================================================
    public function programar(): void
    {
        $this->programarTarea();
    }

    public function programarTarea(): void
    {
        $this->validarFormulario();

        try {
            $payload = $this->construirPayload();

            $fechaProg = null;
            if ($this->momento_ejecucion === TareaProgramada::MOMENTO_FUERA_CICLO) {
                $fechaProg = $this->fecha_programada;
            } elseif ($this->ciclo_facturacion) {
                $fechaProg = Carbon::parse($this->ciclo_facturacion . '-01')->startOfDay();
            }

            $service = app(TareaProgramadaService::class);
            $tarea = $service->programarTarea([
                'tipo_tarea'        => $this->tipo_tarea,
                'momento_ejecucion' => $this->momento_ejecucion,
                'fecha_programada'  => $fechaProg,
                'payload'           => $payload,
            ], auth()->id());

            session()->flash('success', "Tarea #{$tarea->id} ({$tarea->tipo_tarea}) programada exitosamente.");
            $this->resetCampos();
        } catch (Throwable $e) {
            session()->flash('fail', 'Error al programar tarea: ' . $e->getMessage());
        }
    }

    public function cancelar(int $id): void
    {
        $this->cancelarTarea($id);
    }

    public function cancelarTarea(int $id): void
    {
        try {
            $service = app(TareaProgramadaService::class);
            $nombreActor = auth()->user()?->name ?? 'Usuario de Sistemas';
            $service->cancelarTarea($id, 'Cancelada por el usuario de Sistemas (' . $nombreActor . ')');
            session()->flash('success', "Tarea #{$id} cancelada correctamente.");
        } catch (Throwable $e) {
            session()->flash('fail', 'Error al cancelar tarea: ' . $e->getMessage());
        }
    }

    public function ejecutarAhora(int $id): void
    {
        try {
            $service = app(TareaProgramadaService::class);
            $service->ejecutarTarea($id);
            session()->flash('success', "Tarea #{$id} ejecutada exitosamente.");
        } catch (Throwable $e) {
            session()->flash('fail', "Error al ejecutar tarea #{$id}: " . $e->getMessage());
        }
    }

    public function verDetalles(int $id): void
    {
        $tarea = TareaProgramada::findOrFail($id);
        $this->detalle_tarea_id = $tarea->id;

        $fechaProgStr = 'Inmediata';
        if ($tarea->momento_ejecucion === TareaProgramada::MOMENTO_PRE_FACTURACION) {
            $fechaProgStr = $tarea->fecha_programada
                ? 'Pre-Facturación (Ciclo ' . $tarea->fecha_programada->format('m/Y') . ')'
                : 'Pre-Facturación (Próximo Corte)';
        } elseif ($tarea->fecha_programada) {
            $fechaProgStr = $tarea->fecha_programada->format('d/m/Y H:i');
        }

        $this->detalle_tarea_data = [
            'id'               => $tarea->id,
            'tipo_tarea'       => $tarea->tipo_tarea,
            'momento'          => $tarea->momento_ejecucion,
            'estado'           => $tarea->estado,
            'fecha_programada' => $fechaProgStr,
            'intentos'         => $tarea->intentos,
            'payload'          => $tarea->payload,
            'resultado'        => $tarea->resultado,
            'creado_por'       => $tarea->usuarioCreador?->name ?? 'Sistema',
            'created_at'       => $tarea->created_at?->format('d/m/Y H:i:s') ?? '',
        ];
        $this->dispatch('open-modal', name: 'modalDetalleTarea');
    }

    // =========================================================================
    // Helpers Internos de Validación y Mapeo
    // =========================================================================
    protected function validarFormulario(): void
    {
        $rules = [
            'momento_ejecucion' => ['required', Rule::in(TareaProgramada::MOMENTOS_VALIDOS)],
            'tipo_tarea'        => ['required', Rule::in(TareaProgramada::TIPOS_VALIDOS)],
        ];

        if ($this->momento_ejecucion === TareaProgramada::MOMENTO_FUERA_CICLO) {
            $rules['fecha_programada'] = 'required|date';
        } else {
            $rules['ciclo_facturacion'] = 'nullable|date_format:Y-m';
        }

        switch ($this->tipo_tarea) {
            case TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO:
            case TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO:
            case TareaProgramada::TIPO_REACTIVACION_SOCIO:
                $rules['id_socio'] = 'required|integer';
                break;

            case TareaProgramada::TIPO_BAJA_INTEGRANTE:
            case TareaProgramada::TIPO_REACTIVACION_INTEGRANTE:
                $rules['id_integrante'] = 'required|integer';
                break;

            case TareaProgramada::TIPO_CAMBIO_MEMBRESIA:
                $rules['id_socio'] = 'required|integer';
                $rules['clave_anterior'] = 'required|string';
                $rules['nueva_clave'] = 'required|string|different:clave_anterior';
                break;

            case TareaProgramada::TIPO_ASIGNACION_MEMBRESIA:
            case TareaProgramada::TIPO_BAJA_MEMBRESIA:
                $rules['id_socio'] = 'required|integer';
                $rules['clave_membresia'] = 'required|string';
                break;

            case TareaProgramada::TIPO_BAJA_CUOTA_FIJA:
                $rules['id_socio_cuota'] = 'required|integer';
                break;

            case TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA:
                $rules['id_socio'] = 'required|integer';
                $rules['id_cuota'] = 'required|integer';
                $rules['nuevo_monto'] = 'nullable|numeric|min:0';
                break;

            case TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA:
            case TareaProgramada::TIPO_ACTUALIZAR_CUOTA:
                $rules['id_cuota'] = 'required|integer';
                $rules['nuevo_monto'] = 'required|numeric|min:0';
                break;

            case TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA:
                $rules['id_socio_cuota'] = 'required|integer';
                $rules['nuevo_monto'] = 'required|numeric|min:0';
                $rules['posicion_texto'] = ['required', Rule::in(['izquierda', 'derecha'])];
                break;

            case TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA:
                $rules['id_socio'] = 'required|integer';
                break;
        }

        $this->validate($rules);
    }

    protected function construirPayload(): array
    {
        $nombreActor = auth()->user()?->name ?? 'Usuario de Sistemas';
        $actor = 'Sistemas (' . $nombreActor . ')';

        return match ($this->tipo_tarea) {
            TareaProgramada::TIPO_BAJA_TEMPORAL_SOCIO => [
                'id_socio' => $this->id_socio,
                'motivo'   => $this->motivo ?? 'Baja temporal agendada en Sistemas',
                'actor'    => $actor,
            ],
            TareaProgramada::TIPO_BAJA_DEFINITIVA_SOCIO => [
                'id_socio' => $this->id_socio,
                'motivo'   => $this->motivo ?? 'Baja definitiva agendada en Sistemas',
                'actor'    => $actor,
            ],
            TareaProgramada::TIPO_REACTIVACION_SOCIO => [
                'id_socio'          => $this->id_socio,
                'claves_membresias' => array_values(array_filter([$this->clave_membresia])),
                'actor'             => $actor,
            ],
            TareaProgramada::TIPO_BAJA_INTEGRANTE => [
                'id_integrante' => $this->id_integrante,
                'motivo'        => $this->motivo ?? 'Baja de integrante agendada',
                'actor'         => $actor,
            ],
            TareaProgramada::TIPO_REACTIVACION_INTEGRANTE => [
                'id_integrante' => $this->id_integrante,
                'actor'         => $actor,
            ],
            TareaProgramada::TIPO_CAMBIO_MEMBRESIA => [
                'id_socio'        => $this->id_socio,
                'clave_anterior'  => $this->clave_anterior,
                'nueva_clave'     => $this->nueva_clave,
                'actor'           => $actor,
            ],
            TareaProgramada::TIPO_ASIGNACION_MEMBRESIA => [
                'id_socio'        => $this->id_socio,
                'clave_membresia' => $this->clave_membresia,
                'estado'          => 'MEN',
                'actor'           => $actor,
            ],
            TareaProgramada::TIPO_BAJA_MEMBRESIA => [
                'id_socio'        => $this->id_socio,
                'clave_membresia' => $this->clave_membresia,
                'motivo'          => $this->motivo ?? 'Baja de membresía agendada',
                'actor'           => $actor,
            ],
            TareaProgramada::TIPO_BAJA_CUOTA_FIJA => [
                'id_socio_cuota' => $this->id_socio_cuota,
                'motivo'         => $this->motivo ?? 'Baja de cuota fija agendada',
                'actor'          => $actor,
            ],
            TareaProgramada::TIPO_ASIGNACION_CUOTA_FIJA => [
                'id_socio'            => $this->id_socio,
                'id_cuota'            => $this->id_cuota,
                'monto_personalizado' => $this->nuevo_monto,
                'id_locker'           => $this->id_locker,
                'actor'               => $actor,
            ],
            TareaProgramada::TIPO_ACTUALIZACION_MONTO_CUOTA,
            TareaProgramada::TIPO_ACTUALIZAR_CUOTA => [
                'id_cuota'    => $this->id_cuota,
                'nuevo_monto' => $this->nuevo_monto,
                'actor'       => $actor,
            ],
            TareaProgramada::TIPO_ACTUALIZACION_CUOTA_PERSONALIZADA => [
                'id_socio_cuota' => $this->id_socio_cuota,
                'nuevo_monto'    => $this->nuevo_monto,
                'texto_concepto' => $this->texto_concepto,
                'posicion_texto' => $this->posicion_texto,
                'actor'          => $actor,
            ],
            TareaProgramada::TIPO_CAMBIO_ESTADO_FIRMA => [
                'id_socio'  => $this->id_socio,
                'habilitar' => (bool)$this->habilitar_firma,
                'actor'     => $actor,
            ],
            default => throw new \InvalidArgumentException("Tipo de tarea desconocido: {$this->tipo_tarea}"),
        };
    }

    public function resetCampos(): void
    {
        $this->reset([
            'id_socio',
            'motivo',
            'id_integrante',
            'clave_membresia',
            'clave_anterior',
            'nueva_clave',
            'id_cuota',
            'id_socio_cuota',
            'nuevo_monto',
            'texto_concepto',
            'id_locker',
            'busqueda_socio',
        ]);
        $this->habilitar_firma = true;
        $this->posicion_texto = 'izquierda';
        $this->fecha_programada = now()->addHour()->format('Y-m-d\TH:i');
        $this->ciclo_facturacion = now()->format('Y-m');
    }

    public function render()
    {
        return view('livewire.sistemas.recepcion.tareas-programadas');
    }
}
