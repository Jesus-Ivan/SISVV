<?php

namespace App\Models;

use App\Services\AuditoriaService;
use App\Services\CuotaService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class Anualidad extends Model
{
    use HasFactory;
    //Nombre de tabla
    protected $table = 'anualidades';
    //Propiedades restringidas para asignacion masiva
    protected $guarded = ['id'];
    //Clave primaria
    protected $primaryKey = 'id';
    //Conversion de tipos
    protected $casts = [
        'cuotas_fijas_eliminar' => 'array',
        'membresias_cancelar' => 'array',
    ];

    /**
     * Indica si la anualidad contempla una cuota de membresía en sus detalles.
     * Si la anualidad aún no tiene detalles registrados (registros legacy o pruebas mínimas),
     * se toma como válida la presencia de clave_mem_f.
     */
    public function incluyeMembresiaEnDetalles(): bool
    {
        $detalles = $this->detallesAnualidad()->with('cuota')->get();

        if ($detalles->isEmpty()) {
            return !empty($this->clave_mem_f);
        }

        return $detalles->contains(fn($detalle) => $detalle->cuota && !empty($detalle->cuota->clave_membresia));
    }

    /**
     * Vincula lockers mensuales huérfanos en socios_cuotas a los detalles de la anualidad sin id_locker.
     * Debe ejecutarse siempre antes de eliminar cuotas fijas para conservar el id_locker.
     */
    public function vincularLockersMensuales(): void
    {
        $detallesSinLocker = DetalleAnualidad::where('id_anualidad', $this->id)
            ->whereNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get();

        if ($detallesSinLocker->isEmpty()) {
            return;
        }

        $lockersYaAsignados = DetalleAnualidad::where('id_anualidad', $this->id)
            ->whereNotNull('id_locker')
            ->pluck('id_locker')
            ->filter()
            ->values()
            ->all();

        $idsEliminar = array_flip(array_map('intval', array_filter((array) ($this->cuotas_fijas_eliminar ?? []))));

        $cuotasMensualesLocker = SocioCuota::where('id_socio', $this->id_socio)
            ->whereNotNull('id_locker')
            ->whereHas('cuota', function ($q) {
                $q->where('descripcion', 'like', '%LOCKER%')
                    ->orWhere('tipo', 'like', '%LOC%');
            })
            ->get()
            ->sortByDesc(fn($sc) => isset($idsEliminar[(int) $sc->id]) ? 1 : 0)
            ->values();

        foreach ($detallesSinLocker as $detalle) {
            $indexMatch = $cuotasMensualesLocker->search(
                fn($sc) => !in_array($sc->id_locker, $lockersYaAsignados)
            );

            if ($indexMatch === false) {
                break;
            }

            $sc = $cuotasMensualesLocker->pull($indexMatch);
            if ($sc) {
                $detalle->id_locker = $sc->id_locker;
                $detalle->save();
                $lockersYaAsignados[] = $sc->id_locker;
                app(CuotaService::class)->darDeBajaCuotaFija(
                    $sc,
                    "[Cascada automática - vinculación de locker a anualidad #{$this->id}] Cuota mensual reemplazada por detalle anual",
                    liberarLocker: false
                );

                Log::channel('sistemas')->info(
                    'Locker mensual vinculado a detalle de anualidad antes de depurar cuotas fijas.',
                    [
                        'id_socio' => $this->id_socio,
                        'id_anualidad' => $this->id,
                        'id_detalle' => $detalle->id,
                        'id_locker' => $detalle->id_locker,
                        'socio_cuota_id' => $sc->id,
                    ]
                );
            }
        }
    }

    /**
     * Elimina de socios_cuotas las cuotas marcadas explícitamente en cuotas_fijas_eliminar
     * y ejecuta la salvaguarda contra doble cobro para clave_mem_f y lockers incluidos en detalles_anualidades.
     */
    public function eliminarCuotasFijasYSalvaguarda(string $origen = 'Anualidad::activar'): void
    {
        $cuotaService = app(CuotaService::class);

        // 1. Regla principal: eliminar y auditar los IDs explícitamente marcados en cuotas_fijas_eliminar
        $idsEliminar = array_values(array_filter((array) ($this->cuotas_fijas_eliminar ?? [])));
        if (!empty($idsEliminar)) {
            $cuotasMarcadas = SocioCuota::with('cuota')
                ->where('id_socio', $this->id_socio)
                ->whereIn('id', $idsEliminar)
                ->get();

            if ($cuotasMarcadas->isNotEmpty()) {
                $cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasMarcadas,
                    "[Cascada automática - activación de anualidad #{$this->id}] Eliminación de cuota fija anualizada",
                    liberarLocker: false
                );
            }
        }

        // 2. Salvaguarda contra doble cobro: membresía anualizada cuya cuota mensual siga en socios_cuotas
        if (!empty($this->clave_mem_f) && $this->incluyeMembresiaEnDetalles()) {
            $cuotasMembresiaSobrantes = SocioCuota::with('cuota')
                ->where('id_socio', $this->id_socio)
                ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $this->clave_mem_f))
                ->get();

            if ($cuotasMembresiaSobrantes->isNotEmpty()) {
                $idsSobrantes = $cuotasMembresiaSobrantes->pluck('id')->all();
                $cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasMembresiaSobrantes,
                    "[Cascada automática - salvaguarda anualidad #{$this->id}] Eliminación de cuota mensual de membresía {$this->clave_mem_f}",
                    liberarLocker: false
                );

                Log::channel('sistemas')->warning(
                    "Salvaguarda de anualidad activada ({$origen}): eliminada cuota fija mensual de membresía no incluida en cuotas_fijas_eliminar.",
                    [
                        'id_socio' => $this->id_socio,
                        'id_anualidad' => $this->id,
                        'clave_membresia' => $this->clave_mem_f,
                        'socio_cuota_ids' => $idsSobrantes,
                    ]
                );
            }
        }

        // 3. Salvaguarda contra doble cobro: lockers incluidos en detalles_anualidades cuya cuota mensual siga activa
        $lockersAnualidad = $this->detallesAnualidad()
            ->whereNotNull('id_locker')
            ->pluck('id_locker')
            ->filter()
            ->unique()
            ->values()
            ->all();

        if (!empty($lockersAnualidad)) {
            $cuotasLockerSobrantes = SocioCuota::with('cuota')
                ->where('id_socio', $this->id_socio)
                ->whereIn('id_locker', $lockersAnualidad)
                ->get();

            if ($cuotasLockerSobrantes->isNotEmpty()) {
                $idsSobrantes = $cuotasLockerSobrantes->pluck('id')->all();
                $cuotaService->darDeBajaCuotasEnCascada(
                    $cuotasLockerSobrantes,
                    "[Cascada automática - salvaguarda anualidad #{$this->id}] Eliminación de cuota mensual de locker anualizado",
                    liberarLocker: false
                );

                Log::channel('sistemas')->warning(
                    "Salvaguarda de anualidad activada ({$origen}): eliminada cuota fija mensual de locker(s) ya incluidos en detalles_anualidades.",
                    [
                        'id_socio' => $this->id_socio,
                        'id_anualidad' => $this->id,
                        'id_lockers' => $lockersAnualidad,
                        'socio_cuota_ids' => $idsSobrantes,
                    ]
                );
            }
        }
    }

    /**
     * Aplica los efectos de iniciar la anualidad sobre las membresías y cargos fijos del socio:
     * 1. Sincroniza clave_mem_f si difiere del detalle anual y la membresía real en socios_membresias
     * 2. Vincula lockers mensuales huérfanos en detalles_anualidades antes de eliminar cuotas
     * 3. Pone en 'ANU' la membresía anualizada (clave_mem_f) si la anualidad incluye membresía
     * 4. Elimina cuotas_fijas_eliminar y ejecuta salvaguardas contra doble cobro (registrando en sistemas.log)
     * 5. Cancela ('CAN') las membresías marcadas en membresias_cancelar y borra sus cuotas fijas
     *
     * Reusado por el proceso mensual (FacturacionService) y por la activación
     * inmediata al registrar una anualidad ya vigente. No genera las mensualidades del mes.
     */
    public function activar(): void
    {
        $incluyeMembresia = $this->incluyeMembresiaEnDetalles();

        // 1. Sincronización de membresía si clave_mem_f está desfasada respecto al detalle y a socios_membresias (ej. anomalía Socio 1026)
        if ($incluyeMembresia && !empty($this->clave_mem_f)) {
            $existeClaveF = SocioMembresia::where('id_socio', $this->id_socio)
                ->where('clave_membresia', $this->clave_mem_f)
                ->where('estado', '!=', 'CAN')
                ->exists();

            if (!$existeClaveF) {
                $detalleMembresia = $this->detallesAnualidad()
                    ->with('cuota')
                    ->get()
                    ->first(fn($d) => $d->cuota && !empty($d->cuota->clave_membresia));

                $claveDetalle = $detalleMembresia?->cuota?->clave_membresia;

                if ($claveDetalle && $claveDetalle !== $this->clave_mem_f) {
                    $membresiaDetalle = SocioMembresia::where('id_socio', $this->id_socio)
                        ->where('clave_membresia', $claveDetalle)
                        ->where('estado', '!=', 'CAN')
                        ->first();

                    if ($membresiaDetalle) {
                        $claveAnterior = $this->clave_mem_f;
                        $this->clave_mem_f = $membresiaDetalle->clave_membresia;
                        $this->save();

                        Log::channel('sistemas')->warning(
                            'Sincronización preventiva al activar anualidad: clave_mem_f ajustada para coincidir con detalle anual y socios_membresias.',
                            [
                                'id_socio' => $this->id_socio,
                                'id_anualidad' => $this->id,
                                'clave_anterior' => $claveAnterior,
                                'clave_nueva' => $this->clave_mem_f,
                            ]
                        );
                    }
                }
            }
        }

        // 2. Vincular lockers mensuales antes de eliminar cuotas fijas (conserva id_locker)
        $this->vincularLockersMensuales();

        $estadoPrevioMembresia = !empty($this->clave_mem_f)
            ? SocioMembresia::where('id_socio', $this->id_socio)
                ->where('clave_membresia', $this->clave_mem_f)
                ->value('estado')
            : null;

        // 3. Pone en ANU la membresía que entra en anualidad (cuando aplica)
        if ($incluyeMembresia && !empty($this->clave_mem_f)) {
            SocioMembresia::updateOrCreate(
                ['id_socio' => $this->id_socio, 'clave_membresia' => $this->clave_mem_f],
                ['estado' => 'ANU']
            );
        }

        // 4. Eliminar cuotas_fijas_eliminar y aplicar salvaguardas
        $this->eliminarCuotasFijasYSalvaguarda('Anualidad::activar');

        // 5. Cancelar (CAN) las membresías marcadas y eliminar sus cuotas fijas (auditado en cascada)
        $membresiasCanceladas = [];
        if (!empty($this->membresias_cancelar)) {
            $cuotaService = app(CuotaService::class);
            $auditoriaService = app(AuditoriaService::class);

            foreach ($this->membresias_cancelar as $claveCancelar) {
                // Nunca cancelar la membresía que entra en la anualidad
                if ($claveCancelar === $this->clave_mem_f) {
                    continue;
                }

                $mbCancelar = SocioMembresia::where('id_socio', $this->id_socio)
                    ->where('clave_membresia', $claveCancelar)
                    ->first();

                $estadoPrevioCancelar = $mbCancelar?->estado;

                SocioMembresia::where('id_socio', $this->id_socio)
                    ->where('clave_membresia', $claveCancelar)
                    ->update(['estado' => 'CAN']);

                $cuotasCancelar = SocioCuota::with('cuota')
                    ->where('id_socio', $this->id_socio)
                    ->whereHas('cuota', fn($q) => $q->where('clave_membresia', $claveCancelar))
                    ->get();

                if ($cuotasCancelar->isNotEmpty()) {
                    $cuotaService->darDeBajaCuotasEnCascada(
                        $cuotasCancelar,
                        "[Cascada automática - activación de anualidad #{$this->id}] Eliminación de cuota por cancelación de membresía {$claveCancelar}",
                        liberarLocker: false
                    );
                }

                if ($mbCancelar && $estadoPrevioCancelar !== 'CAN') {
                    $auditoriaService->registrarMovimiento(
                        tipoMovimiento: MovimientoAuditoria::TIPO_BAJA_MEMBRESIA,
                        entidadTipo: 'SocioMembresia',
                        entidadId: $claveCancelar,
                        idSocio: $this->id_socio,
                        datosAnteriores: [
                            'clave_membresia' => $claveCancelar,
                            'estado'          => $estadoPrevioCancelar,
                        ],
                        datosNuevos: [
                            'clave_membresia' => $claveCancelar,
                            'estado'          => 'CAN',
                        ],
                        descripcion: "[Cascada automática - activación de anualidad #{$this->id}] Cancelación de membresía {$claveCancelar}"
                    );
                }

                $membresiasCanceladas[] = $claveCancelar;
            }
        }

        // 6. Registrar activación de anualidad en movimientos_auditoria
        app(AuditoriaService::class)->registrarMovimiento(
            tipoMovimiento: MovimientoAuditoria::TIPO_ACTIVACION_ANUALIDAD,
            entidadTipo: 'Anualidad',
            entidadId: $this->id,
            idSocio: $this->id_socio,
            datosAnteriores: [
                'clave_mem_f'      => $this->clave_mem_f,
                'estado_membresia' => $estadoPrevioMembresia,
            ],
            datosNuevos: [
                'clave_mem_f'          => $this->clave_mem_f,
                'estado_membresia'     => $incluyeMembresia ? 'ANU' : $estadoPrevioMembresia,
                'fecha_inicio'         => $this->fecha_inicio,
                'fecha_fin'            => $this->fecha_fin,
                'membresias_cancelar'  => $membresiasCanceladas,
                'cuotas_fijas_eliminar' => array_values(array_filter((array) ($this->cuotas_fijas_eliminar ?? []))),
            ],
            descripcion: "Activación de anualidad #{$this->id} ({$this->fecha_inicio} a {$this->fecha_fin})"
        );
    }

    public function detallesAnualidad(): HasMany
    {
        return $this->hasMany(DetalleAnualidad::class, 'id_anualidad', 'id');
    }
}
