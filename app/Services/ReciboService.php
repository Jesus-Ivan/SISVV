<?php

namespace App\Services;

use App\Models\EstadoCuenta;
use App\Models\MovimientoAuditoria;
use App\Models\Recibo;
use App\Models\SaldoFavor;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

class ReciboService
{
    public function __construct(
        protected ?AuditoriaService $auditoriaService = null
    ) {
        $this->auditoriaService = $auditoriaService ?? app(AuditoriaService::class);
    }

    /**
     * Cancela un recibo de cobro aplicando reversión contable atómica en estados_cuenta.
     * Reintegra saldos a los cargos, descuenta abonos y gestiona saldo_favor.
     * Registra auditoría CANCELACION_RECIBO.
     */
    public function cancelarRecibo(
        int|string|Recibo $recibo,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $reciboModel = $recibo instanceof Recibo
            ? $recibo
            : Recibo::where('folio', $recibo)->firstOrFail();

        // Evitar doble cancelación
        if (str_starts_with((string) $reciboModel->observaciones, '[CANCELADO]')) {
            throw new LogicException("El recibo folio #{$reciboModel->folio} ya se encuentra cancelado.");
        }

        DB::transaction(function () use ($reciboModel, $motivo, $actor) {
            $folio = $reciboModel->folio;
            $observacionesPrevias = $reciboModel->observaciones;
            $totalRecibo = (float) $reciboModel->total;

            // 1. Obtener detalles del recibo
            $detalles = DB::table('detalles_recibo')
                ->where('folio_recibo', $folio)
                ->get();

            // 2. Reversión atómica en libro mayor (estados_cuenta)
            foreach ($detalles as $detalle) {
                $cargo = EstadoCuenta::find($detalle->id_estado_cuenta);
                if ($cargo) {
                    $montoPago = (float) $detalle->monto_pago;
                    $saldoFavorGenerado = (float) $detalle->saldo_favor_generado;
                    $reversionEfectiva = $montoPago - $saldoFavorGenerado;

                    // Revertir abono aplicado
                    $cargo->abono = max(0.00, round((float) $cargo->abono - $montoPago, 2));

                    // Revertir saldo pendiente (reintegrar saldo al cargo original)
                    $cargo->saldo = min((float) $cargo->cargo, round((float) $cargo->saldo + $reversionEfectiva, 2));

                    // Revertir saldo a favor acumulado en el cargo si hubo
                    if ($saldoFavorGenerado > 0) {
                        $cargo->saldo_favor = max(0.00, round((float) $cargo->saldo_favor - $saldoFavorGenerado, 2));
                    }

                    $cargo->save();
                }
            }

            // 3. Reversión y consistencia de saldo_favor
            // A. Si este recibo generó saldo a favor, verificar que no haya sido consumido antes de borrarlo
            $saldosGenerados = SaldoFavor::where('folio_recibo_origen', $folio)->get();
            foreach ($saldosGenerados as $sfGenerado) {
                if ($sfGenerado->aplicado_a !== null) {
                    throw new LogicException(
                        "No se puede cancelar el recibo #{$folio} porque generó un saldo a favor (#{$sfGenerado->id}) " .
                        "que ya fue aplicado en el recibo #{$sfGenerado->aplicado_a}."
                    );
                }
                $sfGenerado->delete();
            }

            // B. Si este recibo consumió saldo a favor previo, liberarlo (restablecer como disponible)
            SaldoFavor::where('aplicado_a', $folio)->update(['aplicado_a' => null]);

            // 4. Marcar recibo como cancelado en observaciones
            $reciboModel->observaciones = trim('[CANCELADO] ' . ($motivo ? "{$motivo} | " : '') . ($observacionesPrevias ?? ''));
            $reciboModel->save();

            // 5. Registrar en bitácora de auditoría
            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_CANCELACION_RECIBO,
                entidadTipo: 'Recibo',
                entidadId: $folio,
                idSocio: $reciboModel->id_socio,
                socioNombre: $reciboModel->nombre,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: [
                    'folio'         => $folio,
                    'total'         => $totalRecibo,
                    'corte_caja'    => $reciboModel->corte_caja,
                    'observaciones' => $observacionesPrevias,
                    'estado'        => 'EMITIDO',
                ],
                datosNuevos: [
                    'estado'          => 'CANCELADO',
                    'saldo_revertido' => $totalRecibo,
                    'motivo'          => $motivo,
                ],
                descripcion: $motivo ?? "Cancelación de recibo folio #{$folio}"
            );
        });
    }

    /**
     * Elimina un cargo de estado de cuenta registrando auditoría previa.
     */
    public function eliminarCargoEstadoCuenta(
        int|EstadoCuenta $cargo,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $cargoModel = $cargo instanceof EstadoCuenta ? $cargo : EstadoCuenta::findOrFail($cargo);

        // Protección contable: no eliminar cargos con abonos registrados sin antes cancelar sus recibos
        if ((float) $cargoModel->abono > 0) {
            throw new LogicException(
                "No es posible eliminar el cargo #{$cargoModel->id} porque registra abonos aplicados (\${$cargoModel->abono}). " .
                "Cancele primero los recibos correspondientes."
            );
        }

        DB::transaction(function () use ($cargoModel, $motivo, $actor) {
            $datosAnteriores = [
                'id'       => $cargoModel->id,
                'id_socio' => $cargoModel->id_socio,
                'concepto' => $cargoModel->concepto,
                'fecha'    => $cargoModel->fecha,
                'cargo'    => (float) $cargoModel->cargo,
                'abono'    => (float) $cargoModel->abono,
                'saldo'    => (float) $cargoModel->saldo,
                'id_cuota' => $cargoModel->id_cuota,
            ];

            $idCargo = $cargoModel->id;
            $idSocio = $cargoModel->id_socio;
            $concepto = $cargoModel->concepto;

            $cargoModel->delete();

            $this->auditoriaService->registrarMovimiento(
                tipoMovimiento: MovimientoAuditoria::TIPO_ELIMINACION_CARGO_ESTADO_CUENTA,
                entidadTipo: 'EstadoCuenta',
                entidadId: $idCargo,
                idSocio: $idSocio,
                idUsuario: auth()->id() ?? null,
                usuarioNombre: $actor,
                datosAnteriores: $datosAnteriores,
                datosNuevos: null,
                descripcion: $motivo ?? "Eliminación de cargo #{$idCargo} ({$concepto})"
            );
        });
    }

    /**
     * Alias de eliminarCargoEstadoCuenta para compatibilidad 100% con tests E2E.
     */
    public function eliminarCargo(
        int|EstadoCuenta $cargo,
        ?string $motivo = null,
        ?string $actor = null
    ): void {
        $this->eliminarCargoEstadoCuenta($cargo, $motivo, $actor);
    }
}
