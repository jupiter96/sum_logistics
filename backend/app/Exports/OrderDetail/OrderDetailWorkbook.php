<?php

namespace App\Exports\OrderDetail;

use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithProperties;

/**
 * The order detail Excel file: one sheet per section, each with a heading row, so it can be
 * read by people and by scripts. Every sheet is always there, empty when the order has none.
 */
final class OrderDetailWorkbook implements WithMultipleSheets, WithProperties
{
    public function __construct(private readonly OrderDetailReport $report)
    {
    }

    public function properties(): array
    {
        return [
            'title'   => 'Order ' . $this->report->orderId,
            'subject' => 'Order details',
            'creator' => $this->report->companyName ?? '',
            'company' => $this->report->companyName ?? '',
        ];
    }

    public function sheets(): array
    {
        $report = $this->report;

        return [
            new OrderDetailSheet('Order', ['Field', 'Value'], [
                ...$report->details,
                ['Notes', $report->notes],
                ['Time zone', $report->timezone],
                ['Generated', $report->generatedAt],
            ]),
            new OrderDetailSheet(
                'Parties',
                ['Role', 'Name', 'Phone', 'Email', 'Reference'],
                array_map(fn (array $party) => [$party['role'], $party['name'], $party['phone'], $party['email'], $party['reference']], $report->parties),
            ),
            new OrderDetailSheet(
                'Route',
                ['#', 'Stop', 'Name', 'Address', 'Phone', 'Status', 'Tracking number'],
                array_map(fn (array $stop, int $index) => [$index + 1, $stop['stop'], $stop['name'], $stop['address'], $stop['phone'], $stop['status'], $stop['tracking_number']], $report->stops, array_keys($report->stops)),
            ),
            new OrderDetailSheet(
                'Items',
                ['Name', 'Type', 'SKU', 'Internal ID', 'Description', 'Weight', 'Weight unit', 'Length', 'Width', 'Height', 'Dimensions unit', 'Declared value', 'Price', 'Currency', 'Destination'],
                array_map(fn (array $item) => [
                    $item['name'],
                    $item['type'],
                    $item['sku'],
                    $item['internal_id'],
                    $item['description'],
                    $item['weight'],
                    $item['weight_unit'],
                    $item['length'],
                    $item['width'],
                    $item['height'],
                    $item['dimensions_unit'],
                    $item['declared_value'],
                    $item['price'],
                    $item['currency'],
                    $item['destination'],
                ], $report->items),
            ),
            new OrderDetailSheet('Charges', ['Description', 'Code', 'Amount', 'Currency'], $this->chargeRows()),
            new OrderDetailSheet(
                'Activity',
                ['Time', 'Status', 'Details', 'Code', 'Location'],
                array_map(fn (array $entry) => [$entry['time'], $entry['status'], $entry['details'], $entry['code'], $entry['location']], $report->activity),
            ),
            new OrderDetailSheet(
                'Custom fields',
                ['Field', 'Value'],
                array_map(fn (array $field) => [$field['label'], $field['value']], $report->customFields),
            ),
        ];
    }

    /**
     * The quote's line items, then a Total row when the order has a total.
     */
    private function chargeRows(): array
    {
        $rows = array_map(fn (array $charge) => [$charge['description'], $charge['code'], $charge['amount'], $charge['amount']?->currency], $this->report->charges);

        if ($total = $this->report->total) {
            $rows[] = ['Total', null, $total, $total->currency];
        }

        return $rows;
    }
}
