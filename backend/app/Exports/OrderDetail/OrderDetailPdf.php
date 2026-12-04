<?php

namespace App\Exports\OrderDetail;

use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdfDocument;

/**
 * The order detail PDF: an A4 page rendered from resources/views/exports/order-detail.blade.php.
 */
final class OrderDetailPdf
{
    public const VIEW = 'exports.order-detail';

    public const DATE_FORMAT = 'j M Y, H:i';

    /**
     * Shown where a field has no value.
     */
    public const EMPTY = '—';

    /**
     * The footer sits in the page's bottom margin (20mm in the view), level with its side margins (14mm).
     */
    private const FOOTER_SIDE_MM = 14;

    private const FOOTER_FROM_BOTTOM_MM = 13;

    private const POINTS_PER_MM = 72 / 25.4;

    public function __construct(private readonly OrderDetailReport $report)
    {
    }

    public function html(): string
    {
        return view(self::VIEW, ['report' => $this->report, 'pdf' => $this])->render();
    }

    public function document(): DomPdfDocument
    {
        $pdf = Pdf::loadHTML($this->html(), 'UTF-8');
        $pdf->setPaper('a4', 'portrait');
        $pdf->setOption([
            // Ships with dompdf and covers Latin, Greek and Cyrillic.
            'defaultFont'             => 'DejaVu Sans',
            // Embed only the glyphs used: the whole font would make a one-page PDF ~900 KB.
            'isFontSubsettingEnabled' => true,
            'isHtml5ParserEnabled'    => true,
            // Nothing in the page is fetched: the QR code is inlined and the rest is text.
            'isRemoteEnabled'         => false,
            'isPhpEnabled'            => false,
        ]);

        $pdf->render();
        $this->drawFooter($pdf);

        return $pdf;
    }

    /**
     * "Order … · Generated …" on the left and "Page X of Y" on the right of every page.
     * Drawn after layout because only then is the page count known.
     */
    private function drawFooter(DomPdfDocument $pdf): void
    {
        $dompdf  = $pdf->getDomPDF();
        $canvas  = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font    = $metrics->getFont('DejaVu Sans');
        $size    = 7;
        $color   = [107 / 255, 114 / 255, 128 / 255];
        $margin  = self::FOOTER_SIDE_MM * self::POINTS_PER_MM;
        $top     = $canvas->get_height() - self::FOOTER_FROM_BOTTOM_MM * self::POINTS_PER_MM;

        $left = sprintf('Order %s · Generated %s (%s)', $this->report->orderId, $this->show($this->report->generatedAt), $this->report->timezone);
        $canvas->page_text($margin, $top, $left, $font, $size, $color);

        // Right-aligned for the widest number this document prints.
        $pages = $canvas->get_page_count();
        $width = $metrics->getTextWidth("Page {$pages} of {$pages}", $font, $size);
        $canvas->page_text($canvas->get_width() - $margin - $width, $top, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, $size, $color);
    }

    /**
     * A value as the PDF prints it.
     */
    public function show(mixed $value): string
    {
        return match (true) {
            $value === null, $value === ''     => self::EMPTY,
            $value instanceof OrderDetailMoney => $value->format(),
            $value instanceof \DateTimeInterface => $value->format(self::DATE_FORMAT),
            is_bool($value)                    => $value ? 'Yes' : 'No',
            default                            => (string) $value,
        };
    }

    /**
     * "2.5 kg"
     */
    public function weight(array $item): string
    {
        return $this->measure([$item['weight']], $item['weight_unit']);
    }

    /**
     * "30 × 20 × 10 cm", leaving out sides that are not set.
     */
    public function dimensions(array $item): string
    {
        return $this->measure([$item['length'], $item['width'], $item['height']], $item['dimensions_unit']);
    }

    private function measure(array $values, ?string $unit): string
    {
        $values = array_filter($values, fn ($value) => $value !== null && $value !== '');
        if (!$values) {
            return self::EMPTY;
        }

        return trim(implode(' × ', $values) . ' ' . ($unit ?? ''));
    }
}
