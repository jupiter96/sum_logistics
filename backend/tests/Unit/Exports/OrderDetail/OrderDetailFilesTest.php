<?php

namespace Tests\Unit\Exports\OrderDetail;

use App\Exports\OrderDetail\OrderDetailPdf;
use App\Exports\OrderDetail\OrderDetailReport;
use App\Exports\OrderDetail\OrderDetailSheet;
use App\Exports\OrderDetail\OrderDetailWorkbook;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use Tests\TestCase;

/**
 * The Excel and PDF files as a reader gets them.
 */
class OrderDetailFilesTest extends TestCase
{
    use BuildsOrders;

    private function report(): OrderDetailReport
    {
        return OrderDetailReport::fromOrder($this->sampleOrder(), 'Asia/Riyadh', $this->at('2026-12-04 12:00:00'));
    }

    private function workbook(): Spreadsheet
    {
        $path = tempnam(sys_get_temp_dir(), 'order-detail') . '.xlsx';
        file_put_contents($path, Excel::raw(new OrderDetailWorkbook($this->report()), ExcelFormat::XLSX));

        try {
            return IOFactory::load($path);
        } finally {
            @unlink($path);
        }
    }

    /**
     * The row whose first cell is $label, as [cell A, cell B].
     */
    private function row(Worksheet $sheet, string $label): array
    {
        foreach ($sheet->getRowIterator() as $row) {
            $index = $row->getRowIndex();
            if ($sheet->getCell("A{$index}")->getValue() === $label) {
                return [$sheet->getCell("A{$index}"), $sheet->getCell("B{$index}")];
            }
        }

        $this->fail("No row {$label} in {$sheet->getTitle()}");
    }

    public function test_the_workbook_has_a_sheet_per_section_with_a_bold_frozen_heading(): void
    {
        $workbook = $this->workbook();

        $this->assertSame(['Order', 'Parties', 'Route', 'Items', 'Charges', 'Activity', 'Custom fields'], $workbook->getSheetNames());

        $items = $workbook->getSheetByName('Items');
        $this->assertSame('Name', $items->getCell('A1')->getValue());
        $this->assertTrue($items->getStyle('A1')->getFont()->getBold());
        $this->assertSame('A2', $items->getFreezePane());
        $this->assertSame('Order order_test123', $workbook->getProperties()->getTitle());
    }

    public function test_text_from_users_is_stored_as_text_never_as_a_formula(): void
    {
        $name = $this->workbook()->getSheetByName('Parties')->getCell('B2');

        $this->assertSame(DataType::TYPE_STRING, $name->getDataType());
        $this->assertSame('=HYPERLINK("http://example.com","click")', $name->getValue());
    }

    public function test_dates_amounts_and_numbers_are_typed_cells(): void
    {
        $workbook = $this->workbook();

        [, $created] = $this->row($workbook->getSheetByName('Order'), 'Created');
        $this->assertSame(DataType::TYPE_NUMERIC, $created->getDataType());
        $this->assertSame(OrderDetailSheet::DATE_FORMAT, $created->getStyle()->getNumberFormat()->getFormatCode());
        $this->assertSame('2026-12-01 11:00', $created->getFormattedValue());

        $items = $workbook->getSheetByName('Items');
        $this->assertSame('00123', $items->getCell('C2')->getValue());
        $this->assertSame(DataType::TYPE_STRING, $items->getCell('C2')->getDataType());
        $this->assertEquals(2.5, $items->getCell('F2')->getValue());
        $this->assertSame(0, (int) $items->getCell('J2')->getValue(), 'A height of 0 is written, not left blank');
        $this->assertSame(DataType::TYPE_NUMERIC, $items->getCell('J2')->getDataType());
        $this->assertEquals(19.99, $items->getCell('L2')->getValue());
        $this->assertSame('#,##0.00', $items->getCell('L2')->getStyle()->getNumberFormat()->getFormatCode());

        $charges = $workbook->getSheetByName('Charges');
        $this->assertSame(['Total', null, 120, 'USD'], [$charges->getCell('A4')->getValue(), $charges->getCell('B4')->getValue(), (int) $charges->getCell('C4')->getValue(), $charges->getCell('D4')->getValue()]);
    }

    public function test_the_order_sheet_says_which_time_zone_the_times_are_in(): void
    {
        [, $timezone] = $this->row($this->workbook()->getSheetByName('Order'), 'Time zone');

        $this->assertSame('Asia/Riyadh', $timezone->getValue());
    }

    public function test_exporting_leaves_phpspreadsheets_global_value_binder_alone(): void
    {
        // maatwebsite installs its own default binder once, when its writer is first built.
        Excel::raw(new OrderDetailWorkbook($this->report()), ExcelFormat::XLSX);
        $before = Cell::getValueBinder();

        Excel::raw(new OrderDetailWorkbook($this->report()), ExcelFormat::XLSX);

        $this->assertSame($before, Cell::getValueBinder());
    }

    public function test_the_pdf_shows_every_section_and_escapes_what_users_typed(): void
    {
        $html = (new OrderDetailPdf($this->report()))->html();

        foreach (['Summary', 'Parties', 'Route', 'Items (1)', 'Charges', 'Custom fields', 'Notes', 'Activity'] as $section) {
            $this->assertStringContainsString($section, $html);
        }
        $this->assertStringContainsString('Ring twice<br />', $html);
        $this->assertStringContainsString('&lt;b&gt;fragile&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>fragile</b>', $html);
        $this->assertStringContainsString('1 Dec 2026, 11:00', $html);
        $this->assertStringContainsString('30 × 20 × 0 cm', $html);
        $this->assertStringContainsString('USD 120.00', $html);
        $this->assertStringContainsString('data:image/png;base64,' . self::PNG, $html);
    }

    public function test_the_pdf_is_a_pdf(): void
    {
        $output = (new OrderDetailPdf($this->report()))->document()->output();

        $this->assertStringStartsWith('%PDF-', $output);
    }
}
