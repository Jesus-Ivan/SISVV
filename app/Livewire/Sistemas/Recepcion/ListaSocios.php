<?php

namespace App\Livewire\Sistemas\Recepcion;

use App\Models\IntegrantesSocio;
use App\Models\MovimientoAuditoria;
use App\Models\Socio;
use App\Services\IntegranteService;
use App\Services\SocioService;
use Livewire\Attributes\Computed;
use Livewire\Component;
use Livewire\WithPagination;

class ListaSocios extends Component
{
    use WithPagination;

    public $search = '';

    // Estado del modal centralizado de Operaciones Excepcionales
    public ?int $socioSeleccionadoId = null;
    public string $tabActiva = 'general';
    public ?string $limiteExcepcionInput = null;
    public string $motivoExcepcion = '';
    public string $motivoBajaDefinitiva = '';
    public string $motivoReactivacionSocio = '';
    public string $motivoReactivacionIntegrante = '';
    public ?string $modalSuccess = null;
    public ?string $modalError = null;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function abrirOperaciones(int $id): void
    {
        $socio = Socio::withTrashed()->findOrFail($id);

        $this->socioSeleccionadoId = $socio->id;
        $this->tabActiva = 'general';
        $this->limiteExcepcionInput = $socio->limite_integrantes_excepcion !== null
            ? (string) $socio->limite_integrantes_excepcion
            : '';
        $this->motivoExcepcion = $this->obtenerMotivoExcepcionActual($socio);
        $this->motivoBajaDefinitiva = '';
        $this->motivoReactivacionSocio = '';
        $this->motivoReactivacionIntegrante = '';
        $this->modalSuccess = null;
        $this->modalError = null;

        $this->dispatch('open-modal', name: 'modalOperacionesSocio');
    }

    public function cambiarTab(string $tab): void
    {
        if (in_array($tab, ['general', 'cuotas', 'integrantes'], true)) {
            $this->tabActiva = $tab;
            $this->modalSuccess = null;
            $this->modalError = null;
        }
    }

    public function cerrarOperaciones(): void
    {
        $this->socioSeleccionadoId = null;
        $this->tabActiva = 'general';
        $this->limiteExcepcionInput = null;
        $this->motivoExcepcion = '';
        $this->motivoBajaDefinitiva = '';
        $this->motivoReactivacionSocio = '';
        $this->motivoReactivacionIntegrante = '';
        $this->modalSuccess = null;
        $this->modalError = null;

        $this->dispatch('close-modal');
    }

    #[Computed]
    public function socioSeleccionado(): ?Socio
    {
        if (!$this->socioSeleccionadoId) {
            return null;
        }

        return Socio::withTrashed()
            ->with(['socioMembresias.membresia'])
            ->find($this->socioSeleccionadoId);
    }

    #[Computed]
    public function detallesIntegrantesSeleccionado(): array
    {
        $socio = $this->socioSeleccionado;
        if (!$socio) {
            return [
                'activos'          => collect(),
                'eliminados'       => collect(),
                'capacidad'        => ['permitido' => false, 'limite' => 0, 'actuales' => 0, 'motivo' => null],
                'ultima_excepcion' => null,
            ];
        }

        $activos = IntegrantesSocio::where('id_socio', $socio->id)
            ->orderBy('id')
            ->get();

        $eliminados = IntegrantesSocio::onlyTrashed()
            ->where('id_socio', $socio->id)
            ->orderByDesc('deleted_at')
            ->get();

        $capacidad = app(SocioService::class)->evaluarCapacidadIntegrantes($socio);
        $ultimaExcepcion = $socio->limite_integrantes_excepcion !== null
            ? MovimientoAuditoria::porSocio($socio->id)
                ->porTipo(MovimientoAuditoria::TIPO_EXCEPCION_INTEGRANTES_SOCIO)
                ->latest('id')
                ->first()
            : null;

        return [
            'activos'          => $activos,
            'eliminados'       => $eliminados,
            'capacidad'        => $capacidad,
            'ultima_excepcion' => $ultimaExcepcion,
        ];
    }

    #[Computed]
    public function ultimaBajaDefinitivaSeleccionado(): ?MovimientoAuditoria
    {
        $socio = $this->socioSeleccionado;
        if (!$socio || !$socio->deleted_at) {
            return null;
        }

        return MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_BAJA_DEFINITIVA_SOCIO)
            ->latest('id')
            ->first();
    }

    // Marca a un socio eliminado utilizando SoftDeleted
    public function deleteSocio($id, ?string $motivo = null): void
    {
        $this->modalSuccess = null;
        $this->modalError = null;

        $motivoFinal = trim((string) ($motivo ?? $this->motivoBajaDefinitiva));
        if ($motivoFinal === '') {
            $motivoFinal = 'Baja definitiva desde lista de socios';
        } elseif (mb_strlen($motivoFinal) > 500) {
            $motivoFinal = mb_substr($motivoFinal, 0, 500);
        }

        try {
            app(SocioService::class)->bajaDefinitiva($id, $motivoFinal);
            $this->motivoBajaDefinitiva = '';
            $mensaje = "Socio #{$id} dado de baja definitiva correctamente.";
            session()->flash('success', $mensaje);
            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalSuccess = $mensaje;
            }
        } catch (\Throwable $e) {
            session()->flash('fail', $e->getMessage());
            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalError = $e->getMessage();
            }
        }
    }

    // Restaura a un socio eliminado
    public function restoreSocio($id, ?string $motivo = null): void
    {
        $this->modalSuccess = null;
        $this->modalError = null;

        $motivoFinal = trim((string) ($motivo ?? $this->motivoReactivacionSocio));
        if ($motivoFinal === '') {
            $motivoFinal = 'Reactivación desde lista de socios';
        } elseif (mb_strlen($motivoFinal) > 500) {
            $motivoFinal = mb_substr($motivoFinal, 0, 500);
        }

        try {
            app(SocioService::class)->reactivar($id, [], auth()->user()?->name, $motivoFinal);
            $this->motivoReactivacionSocio = '';
            $mensaje = "Socio #{$id} restaurado correctamente.";
            session()->flash('success', $mensaje);
            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalSuccess = $mensaje;
            }
        } catch (\Throwable $e) {
            session()->flash('fail', $e->getMessage());
            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalError = $e->getMessage();
            }
        }
    }

    // Alterna la autorización de firma a un socio (habilitar / deshabilitar)
    public function toggleFirma($id): void
    {
        $this->modalSuccess = null;
        $this->modalError = null;

        try {
            $socioService = app(SocioService::class);
            $nuevoEstado = $socioService->toggleFirma($id);

            $estadoTexto = $nuevoEstado ? 'habilitada' : 'deshabilitada';
            $mensaje = "Firma {$estadoTexto} exitosamente para el socio #{$id}.";
            session()->flash('success', $mensaje);

            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalSuccess = $mensaje;
            }
        } catch (\Throwable $e) {
            session()->flash('fail', $e->getMessage());
            if ($this->socioSeleccionadoId === (int) $id) {
                $this->modalError = $e->getMessage();
            }
        }
    }

    public function guardarExcepcionIntegrantes(): void
    {
        $this->modalSuccess = null;
        $this->modalError = null;

        if (!$this->socioSeleccionadoId) {
            return;
        }

        $valorRaw = trim((string) ($this->limiteExcepcionInput ?? ''));

        if ($valorRaw === '') {
            $limite = null;
        } elseif (!ctype_digit($valorRaw) || (int) $valorRaw < 1 || (int) $valorRaw > 255) {
            $this->modalError = 'Ingresa un número entero entre 1 y 255, o deja el campo vacío para restablecer la regla estándar.';
            return;
        } else {
            $limite = (int) $valorRaw;
        }

        try {
            $socio = app(SocioService::class)->actualizarExcepcionIntegrantes(
                $this->socioSeleccionadoId,
                $limite,
                trim($this->motivoExcepcion) !== '' ? trim($this->motivoExcepcion) : null,
                auth()->user()?->name
            );

            $this->limiteExcepcionInput = $socio->limite_integrantes_excepcion !== null
                ? (string) $socio->limite_integrantes_excepcion
                : '';
            $this->motivoExcepcion = $this->obtenerMotivoExcepcionActual($socio);

            $this->modalSuccess = $limite !== null
                ? "Excepción actualizada: el socio #{$socio->id} puede contar con hasta {$limite} integrante(s)."
                : "Excepción removida para el socio #{$socio->id}. Ahora aplica la regla estándar.";
        } catch (\Throwable $e) {
            $this->modalError = $e->getMessage();
        }
    }

    private function obtenerMotivoExcepcionActual(Socio $socio): string
    {
        if ($socio->limite_integrantes_excepcion === null) {
            return '';
        }

        $ultima = MovimientoAuditoria::porSocio($socio->id)
            ->porTipo(MovimientoAuditoria::TIPO_EXCEPCION_INTEGRANTES_SOCIO)
            ->latest('id')
            ->first();

        return (string) ($ultima?->descripcion ?? '');
    }

    public function quitarExcepcionIntegrantes(): void
    {
        $this->limiteExcepcionInput = '';
        $this->guardarExcepcionIntegrantes();
    }

    public function reactivarIntegrante(int $idIntegrante, ?string $motivo = null): void
    {
        $this->modalSuccess = null;
        $this->modalError = null;

        $socio = $this->socioSeleccionado;
        if (!$socio) {
            return;
        }

        $integrante = IntegrantesSocio::onlyTrashed()
            ->where('id', $idIntegrante)
            ->where('id_socio', $socio->id)
            ->first();

        if (!$integrante) {
            $this->modalError = "No se encontró el integrante eliminado #{$idIntegrante} para este socio.";
            return;
        }

        $capacidad = app(SocioService::class)->evaluarCapacidadIntegrantes($socio);
        if (!$capacidad['permitido']) {
            $motivoBase = $capacidad['motivo'] ?? 'El socio no cuenta con cupo disponible para reactivar integrantes.';
            $this->modalError = "{$motivoBase} Ajusta primero el límite excepcional en la sección superior para autorizar la reactivación.";
            return;
        }

        $motivoFinal = trim((string) ($motivo ?? $this->motivoReactivacionIntegrante));
        if ($motivoFinal === '') {
            $motivoFinal = 'Reactivación directa desde Operaciones de Sistemas';
        } elseif (mb_strlen($motivoFinal) > 500) {
            $motivoFinal = mb_substr($motivoFinal, 0, 500);
        }

        try {
            $reactivado = app(IntegranteService::class)->reactivar(
                $integrante,
                auth()->user()?->name,
                $motivoFinal
            );

            $this->motivoReactivacionIntegrante = '';
            $nombre = trim("{$reactivado->nombre_integrante} {$reactivado->apellido_p_integrante} {$reactivado->apellido_m_integrante}");
            $this->modalSuccess = "Integrante {$nombre} (#{$reactivado->id}) reactivado correctamente.";
        } catch (\Throwable $e) {
            $this->modalError = $e->getMessage();
        }
    }

    // Genera enlace PDF de cargos pendientes del estado de cuenta (disponible para socios activos y eliminados)
    public function generarEdoCuenta($id): string
    {
        return route('recepcion.estado.reporte', [
            'socio'   => $id,
            'tipo'    => 'P',
            'vista'   => 'ORD',
            'fInicio' => '2000-01-01',
            'fFin'    => now()->format('Y-m-d'),
            'option'  => 's',
        ]);
    }

    public function render()
    {
        $term = trim((string) $this->search);

        $result = Socio::query()
            ->withTrashed()
            ->with(['socioMembresias.membresia', 'socioMembresia.membresia'])
            ->withCount('integrantesSocio')
            ->when($term !== '', function ($query) use ($term) {
                $query->where(function ($q) use ($term) {
                    $q->where('nombre', 'like', "%{$term}%")
                        ->orWhere('apellido_p', 'like', "%{$term}%")
                        ->orWhere('apellido_m', 'like', "%{$term}%")
                        ->orWhere('id', '=', $term);
                });
            })
            ->orderBy('id', 'asc')
            ->paginate(10);

        return view('livewire.sistemas.recepcion.socios.lista-socios', [
            'listaSocios' => $result,
        ]);
    }
}
