<?php

namespace App\Exports;

use App\Exports\Sheets\Auditoria\CategoriaAuditoriaSheet;
use App\Models\MovimientoAuditoria;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

class AuditoriaExport implements WithMultipleSheets
{
    public function __construct(
        protected Collection $movimientos
    ) {}

    public function sheets(): array
    {
        $sheets = [];
        $tiposAsignados = [];

        foreach (MovimientoAuditoria::categorias() as $meta) {
            $tipos = $meta['tipos'];
            $tiposAsignados = array_merge($tiposAsignados, $tipos);

            $registrosCategoria = $this->movimientos
                ->whereIn('tipo_movimiento', $tipos)
                ->values();

            if ($registrosCategoria->isNotEmpty()) {
                $sheets[] = new CategoriaAuditoriaSheet($meta['titulo'], $registrosCategoria);
            }
        }

        // Salvaguarda: incluir cualquier registro con tipo no clasificado para no omitir datos
        $otros = $this->movimientos
            ->reject(fn ($mov) => in_array($mov->tipo_movimiento, $tiposAsignados, true))
            ->values();

        if ($otros->isNotEmpty()) {
            $sheets[] = new CategoriaAuditoriaSheet('Otros', $otros);
        }

        return $sheets;
    }
}
