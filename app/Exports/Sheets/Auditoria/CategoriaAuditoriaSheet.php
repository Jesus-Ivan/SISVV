<?php

namespace App\Exports\Sheets\Auditoria;

use App\Models\MovimientoAuditoria;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class CategoriaAuditoriaSheet implements FromArray, WithHeadings, WithTitle, WithColumnWidths, WithStyles, WithEvents
{
    public function __construct(
        protected string $titulo,
        protected Collection $movimientos
    ) {}

    public function title(): string
    {
        return mb_substr($this->titulo, 0, 31);
    }

    public function headings(): array
    {
        return [
            'ID',
            'Fecha',
            'Hora',
            'Tipo de Movimiento',
            'Origen',
            'Departamento',
            'Entidad',
            'ID Entidad',
            '# Socio',
            'Socio',
            'Usuario',
            'Descripción / Motivo',
            'Datos Anteriores',
            'Datos Nuevos',
        ];
    }

    public function array(): array
    {
        $rows = [];

        foreach ($this->movimientos as $mov) {
            $rows[] = [
                $mov->id,
                $mov->created_at?->format('Y-m-d') ?? '',
                $mov->created_at?->format('H:i:s') ?? '',
                MovimientoAuditoria::etiquetaTipo((string) $mov->tipo_movimiento),
                $mov->origen,
                $mov->departamento,
                $mov->entidad_tipo,
                $mov->entidad_id,
                $mov->id_socio ?? '—',
                $mov->socio_nombre ?: '—',
                $mov->usuario_nombre ?: 'Sistema',
                $mov->descripcion ?: '—',
                self::formatearDatos(is_array($mov->datos_anteriores) ? $mov->datos_anteriores : null),
                self::formatearDatos(is_array($mov->datos_nuevos) ? $mov->datos_nuevos : null),
            ];
        }

        return $rows;
    }

    public function columnWidths(): array
    {
        return [
            'A' => 9,
            'B' => 12,
            'C' => 10,
            'D' => 30,
            'E' => 14,
            'F' => 16,
            'G' => 18,
            'H' => 12,
            'I' => 10,
            'J' => 26,
            'K' => 22,
            'L' => 36,
            'M' => 40,
            'N' => 40,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        $ultimaFila = $this->movimientos->count() + 1;

        $sheet->getStyle("A1:N{$ultimaFila}")
            ->getAlignment()
            ->setVertical(Alignment::VERTICAL_TOP);

        if ($ultimaFila >= 2) {
            $sheet->getStyle("L2:N{$ultimaFila}")
                ->getAlignment()
                ->setWrapText(true);
        }

        return [
            1 => [
                'font' => [
                    'bold'  => true,
                    'color' => ['rgb' => 'FFFFFF'],
                ],
                'fill' => [
                    'fillType'   => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => '1E3A8A'],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
            ],
        ];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $ultimaFila = $this->movimientos->count() + 1;

                $sheet->freezePane('A2');
                $sheet->setAutoFilter("A1:N{$ultimaFila}");
            },
        ];
    }

    /**
     * Formatea arrays JSON de auditoría en líneas legibles "Clave: Valor" sin sintaxis JSON.
     */
    public static function formatearDatos(?array $datos): string
    {
        if (empty($datos)) {
            return '—';
        }

        $lineas = [];
        foreach ($datos as $clave => $valor) {
            $etiqueta = self::formatearClave((string) $clave);
            $lineas[] = "{$etiqueta}: " . self::formatearValor($valor);
        }

        return implode("\n", $lineas);
    }

    protected static function formatearClave(string $clave): string
    {
        $palabras = explode(' ', str_replace(['_', '-'], ' ', trim($clave)));
        $formateadas = array_map(function (string $palabra) {
            $lower = mb_strtolower($palabra);
            if ($lower === 'id') {
                return 'ID';
            }
            if ($lower === 'ids') {
                return 'IDs';
            }
            return mb_convert_case($lower, MB_CASE_TITLE, 'UTF-8');
        }, $palabras);

        return implode(' ', $formateadas);
    }

    protected static function formatearValor(mixed $valor): string
    {
        if ($valor === null || $valor === '') {
            return '—';
        }

        if (is_bool($valor)) {
            return $valor ? 'Sí' : 'No';
        }

        if (is_scalar($valor)) {
            return (string) $valor;
        }

        if (is_array($valor)) {
            if (empty($valor)) {
                return '—';
            }

            if (array_is_list($valor)) {
                $todosEscalares = true;
                foreach ($valor as $item) {
                    if (is_array($item)) {
                        $todosEscalares = false;
                        break;
                    }
                }

                if ($todosEscalares) {
                    return implode(', ', array_map(fn ($item) => self::formatearValor($item), $valor));
                }

                $items = [];
                foreach ($valor as $idx => $item) {
                    $num = $idx + 1;
                    $items[] = "[{$num}] " . self::formatearValor($item);
                }

                return implode(' | ', $items);
            }

            $pares = [];
            foreach ($valor as $subClave => $subValor) {
                $pares[] = self::formatearClave((string) $subClave) . '=' . self::formatearValor($subValor);
            }

            return implode(', ', $pares);
        }

        return (string) $valor;
    }
}
