<?php

namespace Tests\Unit\Http\Controllers;

use App\Exports\OrderDetail\OrderDetailLoader;
use App\Http\Controllers\OrderDetailExportController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use sum_logistics\FleetOps\Models\Order;
use sum_logistics\Support\ActionMapper;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;
use Tests\Unit\Exports\OrderDetail\BuildsOrders;

class OrderDetailExportControllerTest extends TestCase
{
    use BuildsOrders;

    /**
     * Finds order_test123 for company-1 only, and records every lookup.
     */
    private OrderDetailLoader $loader;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loader = new class($this->sampleOrder()) extends OrderDetailLoader {
            public array $lookups = [];

            public function __construct(private Order $order)
            {
            }

            public function find(string $id, ?string $companyUuid): ?Order
            {
                $this->lookups[] = [$id, $companyUuid];

                return $id === 'order_test123' && $companyUuid === 'company-1' ? $this->order : null;
            }
        };
        $this->app->instance(OrderDetailLoader::class, $this->loader);
    }

    /**
     * A path under FleetOps' console API prefix ("int/v1" unless configured otherwise).
     */
    private function consolePath(string $path): string
    {
        return '/' . trim(config('fleetops.api.routing.prefix') . '/' . config('fleetops.api.routing.internal_prefix', 'int') . '/v1/' . $path, '/');
    }

    private function download(string $path): Response
    {
        return $this->withoutMiddleware()->withSession(['company' => 'company-1'])->get($this->consolePath($path))->baseResponse;
    }

    public function test_the_route_sits_next_to_fleetops_console_order_routes_behind_their_middleware(): void
    {
        $route = Route::getRoutes()->getByName('orders.detail-export');

        $this->assertSame(ltrim($this->consolePath('orders/{id}/export/{format}'), '/'), $route->uri());
        $this->assertSame(['sum_logistics.protected'], $route->middleware());
        $this->assertSame(['GET', 'HEAD'], $route->methods());
        $this->assertSame(OrderDetailExportController::class . '@export', ltrim($route->getActionName(), '\\'));
    }

    public function test_there_is_no_public_api_route_which_would_skip_the_permission_check(): void
    {
        $response = $this->withoutMiddleware()->get('/' . trim(config('fleetops.api.routing.prefix') . '/v1/orders/order_test123/export/pdf', '/'));

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame([], $this->loader->lookups);
    }

    public function test_the_console_route_asks_for_the_export_order_permission(): void
    {
        $controller = new OrderDetailExportController();
        $request    = Request::create($this->consolePath('orders/order_test123/export/pdf'));
        $request->setRouteResolver(fn () => Route::getRoutes()->match($request));

        $this->assertSame('fleet-ops', $controller->getService());
        $this->assertSame('order', $controller->getResourceSingularName());
        $this->assertSame('export', ActionMapper::resolve($request, 'order'));
    }

    public function test_only_pdf_and_xlsx_are_offered(): void
    {
        $this->assertSame(404, $this->download('orders/order_test123/export/csv')->getStatusCode());
        $this->assertSame([], $this->loader->lookups);
    }

    public function test_an_order_of_another_company_or_unknown_is_not_found(): void
    {
        $response = $this->download('orders/order_other/export/pdf');

        $this->assertSame(404, $response->getStatusCode());
        $this->assertSame(['errors' => ['Order not found.']], json_decode($response->getContent(), true));
        $this->assertSame([['order_other', 'company-1']], $this->loader->lookups);
    }

    public function test_the_pdf_downloads_named_after_the_order(): void
    {
        $response = $this->download('orders/order_test123/export/pdf');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertSame('attachment; filename=order_test123.pdf', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('%PDF-', $response->getContent());
    }

    public function test_the_pdf_can_open_in_the_browser(): void
    {
        $response = $this->download('orders/order_test123/export/pdf?disposition=inline');

        $this->assertSame('inline; filename=order_test123.pdf', $response->headers->get('Content-Disposition'));
    }

    public function test_the_excel_file_downloads_named_after_the_order(): void
    {
        $response = $this->download('orders/order_test123/export/xlsx');

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('attachment; filename=order_test123.xlsx', $response->headers->get('Content-Disposition'));
        $this->assertSame('PK', substr(file_get_contents($response->getFile()->getPathname()), 0, 2));
    }

    public function test_times_follow_the_asked_time_zone_then_the_users_then_the_apps(): void
    {
        $controller = new class() extends OrderDetailExportController {
            public function zoneFor(Request $request): string
            {
                return $this->timezone($request);
            }
        };
        $request = fn (string $query, ?string $userZone) => tap(Request::create('/?' . $query), fn (Request $request) => $request->setUserResolver(fn () => $userZone ? (object) ['timezone' => $userZone] : null));

        config(['app.timezone' => 'Europe/Istanbul']);

        $this->assertSame('Asia/Tokyo', $controller->zoneFor($request('timezone=Asia/Tokyo', 'Asia/Riyadh')));
        $this->assertSame('Asia/Riyadh', $controller->zoneFor($request('timezone=Not/AZone', 'Asia/Riyadh')));
        $this->assertSame('Europe/Istanbul', $controller->zoneFor($request('', null)));
        $this->assertSame('Europe/Istanbul', $controller->zoneFor($request('timezone[]=x', 'Mars/Base')));
    }
}
