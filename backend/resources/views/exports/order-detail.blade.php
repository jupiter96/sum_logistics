{{--
    The order detail PDF, rendered by App\Exports\OrderDetail\OrderDetailPdf with dompdf.
    dompdf supports CSS 2.1 and tables, not flexbox or grid, so the layout is tables.
    Short sections are kept on one page (.keep); long tables break between rows and repeat
    their heading row. The footer is drawn by OrderDetailPdf after layout, because dompdf
    cannot count pages in CSS; keep the side margins here in step with its FOOTER_* values.
    Colours are the console's navy theme (frontend/lib/navy-theme/remap.js).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=UTF-8">
    <title>Order {{ $report->orderId }}</title>
    <style>
        @page { margin: 16mm 14mm 20mm 14mm; }
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5pt; line-height: 1.4; color: #1f2937; margin: 0; }
        table { width: 100%; border-collapse: collapse; }
        /* Long emails, ids and addresses wrap inside their cell instead of widening the table. */
        td, th { overflow-wrap: anywhere; }

        .header { border-bottom: 2px solid #1f3d78; margin-bottom: 4px; }
        .header td { vertical-align: top; padding-bottom: 8px; }
        .company { font-size: 8pt; color: #6b7280; text-transform: uppercase; letter-spacing: 0.5px; }
        h1 { font-size: 16pt; color: #0f1f3f; margin: 2px 0 3px 0; }
        .badge { padding: 1px 6px; background-color: #e2e9f5; color: #193264; font-weight: bold; font-size: 8pt; }
        .qr { width: 84px; text-align: right; }
        .qr img { width: 80px; height: 80px; }

        .keep { page-break-inside: avoid; }
        h2 { font-size: 9.5pt; color: #1f3d78; text-transform: uppercase; letter-spacing: 0.4px; margin: 14px 0 5px 0; padding-bottom: 3px; border-bottom: 1px solid #e5e7eb; page-break-after: avoid; }
        .muted, .sub { color: #6b7280; }
        .sub { font-size: 7.5pt; }
        .num { text-align: right; }
        .num, .nowrap { white-space: nowrap; }

        .facts td { padding: 2px 8px 2px 0; vertical-align: top; }
        .facts td.label { width: 36%; color: #6b7280; }

        .grid th { text-align: left; font-size: 7pt; text-transform: uppercase; color: #193264; background-color: #f2f5fb; padding: 4px 6px; border-bottom: 1px solid #c4d3eb; }
        .grid th.num { text-align: right; }
        .grid td { padding: 4px 6px; vertical-align: top; border-bottom: 1px solid #eef0f3; }
        .grid tr { page-break-inside: avoid; }
        /* A heading row is never left at the bottom of a page without a row under it. */
        .grid thead tr { page-break-after: avoid; }
        .grid tr.total td { font-weight: bold; border-top: 1px solid #c4d3eb; border-bottom: 0; }

        .notes { padding: 6px 8px; background-color: #fafafa; border: 1px solid #e5e7eb; }
    </style>
</head>
<body>
    <table class="header">
        <tr>
            <td>
                @if ($report->companyName)
                    <div class="company">{{ $report->companyName }}</div>
                @endif
                <h1>Order details</h1>
                <div>
                    <strong>{{ $report->orderId }}</strong>
                    @if ($report->detail('Tracking number'))
                        <span class="muted">&middot; Tracking {{ $report->detail('Tracking number') }}</span>
                    @endif
                </div>
                <div style="margin-top: 5px;"><span class="badge">{{ $pdf->show($report->detail('Status')) }}</span></div>
            </td>
            @if ($report->qrCode)
                <td class="qr"><img src="data:image/png;base64,{{ $report->qrCode }}" alt=""></td>
            @endif
        </tr>
    </table>

    <div class="keep">
        <h2>Summary</h2>
        <table>
            <tr>
                @foreach (array_chunk($report->details, (int) ceil(count($report->details) / 2)) as $column)
                    <td style="width: 50%; vertical-align: top;">
                        <table class="facts">
                            @foreach ($column as $detail)
                                <tr>
                                    <td class="label">{{ $detail[0] }}</td>
                                    <td>{{ $pdf->show($detail[1]) }}</td>
                                </tr>
                            @endforeach
                        </table>
                    </td>
                @endforeach
            </tr>
        </table>
    </div>

    @if ($report->parties)
        <div class="keep">
            <h2>Parties</h2>
            <table class="grid">
                <tr>
                    <th style="width: 13%;">Role</th>
                    <th style="width: 25%;">Name</th>
                    <th style="width: 18%;">Phone</th>
                    <th style="width: 26%;">Email</th>
                    <th style="width: 18%;">Reference</th>
                </tr>
                @foreach ($report->parties as $party)
                    <tr>
                        <td>{{ $party['role'] }}</td>
                        <td>{{ $pdf->show($party['name']) }}</td>
                        <td class="nowrap">{{ $pdf->show($party['phone']) }}</td>
                        <td>{{ $pdf->show($party['email']) }}</td>
                        <td>{{ $pdf->show($party['reference']) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if ($report->stops)
        <h2>Route</h2>
        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 11%;">Stop</th>
                    <th style="width: 45%;">Place</th>
                    <th style="width: 15%;">Phone</th>
                    <th style="width: 13%;">Status</th>
                    <th style="width: 16%;">Tracking</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->stops as $stop)
                    <tr>
                        <td>{{ $stop['stop'] }}</td>
                        <td>
                            <strong>{{ $pdf->show($stop['name'] ?? $stop['address']) }}</strong>
                            @if ($stop['name'] && $stop['address'])
                                <div class="sub">{{ $stop['address'] }}</div>
                            @endif
                        </td>
                        <td class="nowrap">{{ $pdf->show($stop['phone']) }}</td>
                        <td>{{ $pdf->show($stop['status']) }}</td>
                        <td>{{ $pdf->show($stop['tracking_number']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($report->items)
        <h2>Items ({{ count($report->items) }})</h2>
        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 26%;">Item</th>
                    <th style="width: 9%;">Weight</th>
                    <th style="width: 16%;">Dimensions</th>
                    <th class="num" style="width: 13%;">Declared value</th>
                    <th class="num" style="width: 13%;">Price</th>
                    <th style="width: 23%;">Destination</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->items as $item)
                    <tr>
                        <td>
                            <strong>{{ $pdf->show($item['name']) }}</strong>
                            @php($itemInfo = array_filter([$item['sku'] ? 'SKU ' . $item['sku'] : null, $item['type'], $item['description']]))
                            @if ($itemInfo)
                                <div class="sub">{{ implode(' · ', $itemInfo) }}</div>
                            @endif
                        </td>
                        <td class="nowrap">{{ $pdf->weight($item) }}</td>
                        <td class="nowrap">{{ $pdf->dimensions($item) }}</td>
                        <td class="num">{{ $pdf->show($item['declared_value']) }}</td>
                        <td class="num">{{ $pdf->show($item['price']) }}</td>
                        <td>{{ $pdf->show($item['destination']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($report->charges || $report->total)
        <div class="keep">
            <h2>Charges</h2>
            <table class="grid">
                <tr>
                    <th style="width: 62%;">Description</th>
                    <th style="width: 18%;">Code</th>
                    <th class="num" style="width: 20%;">Amount</th>
                </tr>
                @foreach ($report->charges as $charge)
                    <tr>
                        <td>{{ $pdf->show($charge['description']) }}</td>
                        <td>{{ $pdf->show($charge['code']) }}</td>
                        <td class="num">{{ $pdf->show($charge['amount']) }}</td>
                    </tr>
                @endforeach
                @if ($report->total)
                    <tr class="total">
                        <td colspan="2">Total</td>
                        <td class="num">{{ $pdf->show($report->total) }}</td>
                    </tr>
                @endif
            </table>
        </div>
    @endif

    @if ($report->customFields)
        <div class="keep">
            <h2>Custom fields</h2>
            <table class="facts">
                @foreach ($report->customFields as $field)
                    <tr>
                        <td class="label" style="width: 30%;">{{ $field['label'] }}</td>
                        <td>{{ $pdf->show($field['value']) }}</td>
                    </tr>
                @endforeach
            </table>
        </div>
    @endif

    @if ($report->notes)
        <div class="keep">
            <h2>Notes</h2>
            <div class="notes">{!! nl2br(e($report->notes)) !!}</div>
        </div>
    @endif

    @if ($report->activity)
        <h2>Activity</h2>
        <table class="grid">
            <thead>
                <tr>
                    <th style="width: 19%;">Time</th>
                    <th style="width: 20%;">Status</th>
                    <th style="width: 38%;">Details</th>
                    <th style="width: 23%;">Location</th>
                </tr>
            </thead>
            <tbody>
                @foreach ($report->activity as $entry)
                    <tr>
                        <td class="nowrap">{{ $pdf->show($entry['time']) }}</td>
                        <td>{{ $pdf->show($entry['status']) }}</td>
                        <td>{{ $pdf->show($entry['details']) }}</td>
                        <td>{{ $pdf->show($entry['location']) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif
</body>
</html>
