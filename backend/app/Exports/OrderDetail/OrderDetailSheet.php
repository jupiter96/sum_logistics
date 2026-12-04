<?php

namespace App\Exports\OrderDetail;

use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One sheet of the order detail workbook: a bold, frozen heading row, then the rows as given.
 *
 * The sheet writes its own cells, each with an explicit type, instead of handing rows to
 * maatwebsite (FromArray). Typing cells that way would need WithCustomValueBinder, which
 * makes the sheet PhpSpreadsheet's global value binder and leaves it there after the
 * export, so every later spreadsheet read or write in the same Octane worker would get it.
 */
final class OrderDetailSheet implements WithTitle, WithEvents
{
    public const DATE_FORMAT = 'yyyy-mm-dd hh:mm';

    /**
     * @param list<string>      $headings
     * @param list<list<mixed>> $rows     strings, numbers, booleans, dates, OrderDetailMoney or null
     */
    public function __construct(
        private readonly string $title,
        private readonly array $headings,
        private readonly array $rows,
    ) {
    }

    public function title(): string
    {
        return $this->title;
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => fn (AfterSheet $event) => $this->fill($event->sheet->getDelegate()),
        ];
    }

    public function fill(Worksheet $sheet): void
    {
        foreach ([$this->headings, ...$this->rows] as $rowIndex => $row) {
            foreach (array_values($row) as $columnIndex => $value) {
                $this->write($sheet->getCell(Coordinate::stringFromColumnIndex($columnIndex + 1) . ($rowIndex + 1)), $value);
            }
        }

        $lastColumn = Coordinate::stringFromColumnIndex(max(1, count($this->headings)));
        $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true);
        $sheet->freezePane('A2');
        foreach (range(1, count($this->headings)) as $column) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
        }
    }

    /**
     * Strings are always stored as text: the values come from customers, drivers and imports,
     * and a string such as "=HYPERLINK(...)" must not become a live formula. Dates become real
     * Excel dates and amounts numbers, so both sort and sum.
     */
    private function write(Cell $cell, mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if ($value instanceof OrderDetailMoney) {
            $cell->setValueExplicit($value->major(), DataType::TYPE_NUMERIC);
            $cell->getStyle()->getNumberFormat()->setFormatCode($value->numberFormat());

            return;
        }

        if ($value instanceof \DateTimeInterface) {
            $cell->setValueExplicit(Date::PHPToExcel($value), DataType::TYPE_NUMERIC);
            $cell->getStyle()->getNumberFormat()->setFormatCode(self::DATE_FORMAT);

            return;
        }

        match (true) {
            is_bool($value)                    => $cell->setValueExplicit($value, DataType::TYPE_BOOL),
            is_int($value) || is_float($value) => $cell->setValueExplicit($value, DataType::TYPE_NUMERIC),
            default                            => $cell->setValueExplicit((string) $value, DataType::TYPE_STRING),
        };
    }
}
