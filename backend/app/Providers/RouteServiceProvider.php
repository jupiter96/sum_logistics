<?php

namespace App\Providers;

use App\Http\Controllers\DashboardStatisticsController;
use App\Http\Controllers\OrderDetailExportController;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * Where to send an already-authenticated request that hits a guest-only route.
     *
     * App\Http\Middleware\RedirectIfAuthenticated (the `guest` alias in
     * App\Http\Kernel) redirects to this constant. It was dropped when the stock
     * Laravel provider was replaced, so the alias would fatal with "Undefined
     * constant" the moment any route actually used it. No route does today,
     * which is why nothing caught it — the console is served separately, so the
     * only sensible in-app target is the API root.
     */
    public const HOME = '/';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->routes(
            function () {
                Route::get(
                    '/health',
                    function (Request $request) {
                        return response()->json(
                            [
                                'status' => 'ok',
                                'time' => microtime(true) - $request->attributes->get('request_start_time')
                            ]
                        );
                    }
                );

                $this->mapOrderDetailExportRoutes();
                $this->mapDashboardStatisticsRoutes();
            }
        );
    }

    /**
     * The console dashboard's statistics (App\Http\Controllers\DashboardStatisticsController),
     * beside core-api's own console routes: same prefix and middleware group, so the company
     * comes from the session. The controller checks each section's IAM permission itself.
     * Console only, for the reason given at mapOrderDetailExportRoutes().
     */
    protected function mapDashboardStatisticsRoutes(): void
    {
        Route::prefix(trim(config('sum_logistics.api.routing.prefix') . '/' . config('sum_logistics.api.routing.internal_prefix', 'int') . '/v1/dashboard/statistics', '/'))
            ->middleware('sum_logistics.protected')
            ->name('dashboard.statistics.')
            ->group(function () {
                Route::get('/', [DashboardStatisticsController::class, 'summary'])->name('summary');
                Route::get('{section}', [DashboardStatisticsController::class, 'records'])
                    ->whereIn('section', DashboardStatisticsController::SECTIONS)
                    ->name('records');
            });
    }

    /**
     * Order detail downloads (App\Http\Controllers\OrderDetailExportController), next to
     * FleetOps' console order routes: same prefix, same middleware group, so the caller's
     * company comes from the session and IAM permissions are checked.
     *
     * Deliberately not on the public API (v1/...): that group runs no IAM check and also
     * accepts console sign-in tokens, so a route there would let any console user skip the
     * "export order" permission.
     *
     * Registered after FleetOps' routes, which is safe because none of them matches
     * orders/{id}/export/{format}.
     */
    protected function mapOrderDetailExportRoutes(): void
    {
        Route::prefix(trim(config('fleetops.api.routing.prefix') . '/' . config('fleetops.api.routing.internal_prefix', 'int') . '/v1', '/'))
            ->middleware('sum_logistics.protected')
            ->get('orders/{id}/export/{format}', [OrderDetailExportController::class, 'export'])
            ->whereIn('format', OrderDetailExportController::FORMATS)
            ->name('orders.detail-export');
    }
}
