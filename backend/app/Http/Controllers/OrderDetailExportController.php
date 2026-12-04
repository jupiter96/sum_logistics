<?php

namespace App\Http\Controllers;

use App\Exports\OrderDetail\OrderDetailLoader;
use App\Exports\OrderDetail\OrderDetailPdf;
use App\Exports\OrderDetail\OrderDetailReport;
use App\Exports\OrderDetail\OrderDetailWorkbook;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * Downloads one order's details as a PDF or an Excel file.
 *
 *     GET {fleetops prefix}/int/v1/orders/{id}/export/{pdf|xlsx}
 *
 * Console only, signed in. {id} is the order's public id or uuid; only orders of the
 * caller's company are found.
 * Times are shown in ?timezone= (an IANA name such as Asia/Riyadh), else the user's time
 * zone, else the app's. ?disposition=inline shows a PDF in the browser instead of
 * downloading it.
 *
 * Routes: App\Providers\RouteServiceProvider::mapOrderDetailExportRoutes().
 */
class OrderDetailExportController extends Controller
{
    public const FORMATS = ['pdf', 'xlsx'];

    public function export(Request $request, OrderDetailLoader $loader, string $id, string $format): Response
    {
        $order = $loader->find($id, session('company'));
        if (!$order) {
            return response()->error('Order not found.', 404);
        }

        $report = OrderDetailReport::fromOrder($order, $this->timezone($request));
        $name   = $report->fileName();

        if ($format === 'xlsx') {
            return Excel::download(new OrderDetailWorkbook($report), $name . '.xlsx', ExcelFormat::XLSX);
        }

        $pdf = (new OrderDetailPdf($report))->document();

        return $request->query('disposition') === 'inline' ? $pdf->stream($name . '.pdf') : $pdf->download($name . '.pdf');
    }

    /**
     * Read by core-api's AuthorizationGuard, which the console routes run: with these, it
     * requires the "fleet-ops export order" permission (or a wildcard over it), the same
     * one as FleetOps' own order list export. The action comes from the method name,
     * export(), which FleetOps lists as an order action. Admins are not checked.
     */
    public function getService(): string
    {
        return 'fleet-ops';
    }

    public function getResourceSingularName(): string
    {
        return 'order';
    }

    protected function timezone(Request $request): string
    {
        $candidates = [$request->query('timezone'), data_get($request->user(), 'timezone'), config('app.timezone')];

        foreach ($candidates as $timezone) {
            if (is_string($timezone) && in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                return $timezone;
            }
        }

        return 'UTC';
    }
}
