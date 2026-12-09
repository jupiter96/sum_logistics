<?php

namespace App\Providers;

use App\Http\Controllers\Admin\OrganizationController;
use App\Http\Controllers\Admin\OrganizationMemberController;
use App\Http\Controllers\DashboardStatisticsController;
use App\Http\Controllers\OrderDetailExportController;
use App\Http\Controllers\OrganizationAccessController;
use App\Http\Middleware\EnsureOrganizationIsOpen;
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
        $this->closeOrganizations();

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
                $this->mapOrganizationAdminRoutes();
                $this->mapOrganizationAccessRoute();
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
     * Managing the platform's organizations (App\Http\Controllers\Admin\*), beside core-api's own
     * console routes. Console only, for the reason given at mapOrderDetailExportRoutes(); every
     * action takes an AdminRequest, so only system admins get through.
     */
    protected function mapOrganizationAdminRoutes(): void
    {
        Route::prefix(trim(config('sum_logistics.api.routing.prefix') . '/' . config('sum_logistics.api.routing.internal_prefix', 'int') . '/v1/admin/organizations', '/'))
            ->middleware('sum_logistics.protected')
            ->name('admin.organizations.')
            ->group(function () {
                Route::get('summary', [OrganizationController::class, 'summary'])->name('summary');
                Route::get('archived', [OrganizationController::class, 'archived'])->name('archived');
                Route::get('people', [OrganizationController::class, 'people'])->name('people');
                Route::post('/', [OrganizationController::class, 'store'])->name('store');
                Route::post('bulk', [OrganizationController::class, 'bulk'])->name('bulk');

                Route::get('{id}', [OrganizationController::class, 'show'])->name('show');
                Route::patch('{id}', [OrganizationController::class, 'update'])->name('update');
                Route::delete('{id}', [OrganizationController::class, 'destroy'])->name('archive');
                Route::post('{id}/restore', [OrganizationController::class, 'restore'])->name('restore');

                Route::get('{id}/members', [OrganizationMemberController::class, 'index'])->name('members');
                Route::post('{id}/members', [OrganizationMemberController::class, 'store'])->name('members.store');
                Route::patch('{id}/members/{user}', [OrganizationMemberController::class, 'updateRole'])->name('members.role');
                Route::get('{id}/roles', [OrganizationMemberController::class, 'roles'])->name('roles');
                Route::get('{id}/invitations', [OrganizationMemberController::class, 'invitations'])->name('invitations');
                Route::post('{id}/invitations/{invite}/resend', [OrganizationMemberController::class, 'resendInvitation'])->name('invitations.resend');
                Route::delete('{id}/invitations/{invite}', [OrganizationMemberController::class, 'revokeInvitation'])->name('invitations.revoke');
            });
    }

    /**
     * Tells a console user whether their organization is open to them. Under auth/, which stays
     * open when it is not.
     */
    protected function mapOrganizationAccessRoute(): void
    {
        Route::prefix(trim(config('sum_logistics.api.routing.prefix') . '/' . config('sum_logistics.api.routing.internal_prefix', 'int') . '/v1/auth', '/'))
            ->middleware('sum_logistics.protected')
            ->get('organization-access', [OrganizationAccessController::class, 'show'])
            ->name('auth.organization-access');
    }

    /**
     * Keeps members and API keys out of suspended and archived organizations, on every console
     * and public API route. The groups are core-api's; they already end with its own middleware
     * here, so the organization is known by the time this runs.
     */
    protected function closeOrganizations(): void
    {
        Route::pushMiddlewareToGroup('sum_logistics.protected', EnsureOrganizationIsOpen::class);
        Route::pushMiddlewareToGroup('sum_logistics.api', EnsureOrganizationIsOpen::class . ':api');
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
