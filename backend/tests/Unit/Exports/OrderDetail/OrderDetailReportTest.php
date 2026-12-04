<?php

namespace Tests\Unit\Exports\OrderDetail;

use App\Exports\OrderDetail\OrderDetailMoney;
use App\Exports\OrderDetail\OrderDetailReport;
use Illuminate\Support\Facades\DB;
use sum_logistics\FleetOps\Models\Contact;
use sum_logistics\FleetOps\Models\Order;
use sum_logistics\Models\Transaction;
use Tests\TestCase;

class OrderDetailReportTest extends TestCase
{
    use BuildsOrders;

    private function report(?Order $order = null, string $timezone = 'Asia/Riyadh'): OrderDetailReport
    {
        return OrderDetailReport::fromOrder($order ?? $this->sampleOrder(), $timezone, $this->at('2026-12-04 12:00:00'));
    }

    public function test_the_details_are_readable_and_dates_are_in_the_readers_time_zone(): void
    {
        $report = $this->report();

        $this->assertSame('order_test123', $report->orderId);
        $this->assertSame('Summit Freight', $report->companyName);
        $this->assertSame('TRK0001', $report->detail('Tracking number'));
        $this->assertSame('Driver Enroute', $report->detail('Status'));
        $this->assertSame('Transport', $report->detail('Type'));
        $this->assertSame('Same day', $report->detail('Service'));
        $this->assertSame('Olive Ops', $report->detail('Created by'));
        $this->assertSame('2026-12-01 11:00', $report->detail('Created')->format('Y-m-d H:i'));
        $this->assertSame('Asia/Riyadh', $report->detail('Scheduled for')->getTimezone()->getName());
        $this->assertNull($report->detail('Dispatched'));
        $this->assertSame('Required (Signature)', $report->detail('Proof of delivery'));
        $this->assertSame('12.3 km', $report->detail('Distance'));
        $this->assertSame('1 h 5 min', $report->detail('Estimated time'));
        $this->assertSame('2026-12-04 15:00', $report->generatedAt->format('Y-m-d H:i'));
    }

    public function test_an_order_without_a_status_or_config_shows_what_it_has(): void
    {
        $report = $this->report($this->sampleOrder(['status' => null, 'pod_required' => false, 'distance' => 640, 'time' => 20], ['orderConfig' => null]));

        $this->assertNull($report->detail('Status'));
        $this->assertSame('Transport', $report->detail('Type'));
        $this->assertSame('Not required', $report->detail('Proof of delivery'));
        $this->assertSame('640 m', $report->detail('Distance'));
        $this->assertSame('Under 1 min', $report->detail('Estimated time'));
    }

    public function test_parties_are_the_customer_driver_and_vehicle_the_order_has(): void
    {
        $parties = $this->report()->parties;

        $this->assertSame(['Customer', 'Driver', 'Vehicle'], array_column($parties, 'role'));
        $this->assertSame(['role' => 'Driver', 'name' => 'Dana Driver', 'phone' => '+966500000003', 'email' => 'dana@example.com', 'reference' => 'driver_1'], $parties[1]);
        $this->assertSame('Truck 7', $parties[2]['name']);
        $this->assertSame('ABC-123', $parties[2]['reference']);
    }

    public function test_the_route_runs_pickup_then_waypoints_in_order_then_dropoff(): void
    {
        $stops = $this->report()->stops;

        $this->assertSame(['Pickup', 'Stop 1', 'Stop 2', 'Dropoff'], array_column($stops, 'stop'));
        $this->assertSame(['Warehouse A', 'First stop', 'Second stop', 'Shop B'], array_column($stops, 'name'));
        $this->assertSame('9 King Fahd Road, Unit 4, Riyadh, 12211', $stops[3]['address']);
        $this->assertSame(['Completed', 'WP-1'], [$stops[1]['status'], $stops[1]['tracking_number']]);
        $this->assertNull($stops[0]['status']);
    }

    public function test_items_keep_numbers_as_numbers_and_codes_as_text(): void
    {
        $item = $this->report()->items[0];

        $this->assertSame('Box', $item['name']);
        $this->assertSame('Parcel', $item['type']);
        $this->assertSame('00123', $item['sku']);
        $this->assertSame(2.5, $item['weight']);
        $this->assertSame([30, 20, 0], [$item['length'], $item['width'], $item['height']]);
        $this->assertSame('USD 19.99', $item['declared_value']->format());
        $this->assertSame('USD 45.50', $item['price']->format());
        $this->assertSame('Shop B', $item['destination']);
    }

    public function test_charges_are_the_quote_lines_in_the_quote_currency_with_its_total(): void
    {
        $report = $this->report();

        $this->assertSame(['Base fee', 'Fuel'], array_column($report->charges, 'description'));
        $this->assertSame('USD 100.00', $report->charges[0]['amount']->format());
        $this->assertSame('USD 120.00', $report->total->format());
    }

    public function test_without_a_quote_the_total_is_the_transaction_amount(): void
    {
        $order = $this->sampleOrder([], [
            'purchaseRate' => null,
            'transaction'  => $this->model(Transaction::class, ['amount' => 5000, 'currency' => 'JPY']),
        ]);

        $report = $this->report($order);

        $this->assertSame([], $report->charges);
        $this->assertSame('JPY 5,000', $report->total->format());
    }

    public function test_activity_is_oldest_first(): void
    {
        $activity = $this->report()->activity;

        $this->assertSame(['Order created', 'Driver en route'], array_column($activity, 'status'));
        $this->assertSame('2026-12-01 13:00', $activity[1]['time']->format('Y-m-d H:i'));
        $this->assertSame('Riyadh, SA', $activity[1]['location']);
    }

    public function test_custom_fields_follow_the_field_order_and_lists_are_joined(): void
    {
        $this->assertSame([
            ['label' => 'Gate code', 'value' => '4471'],
            ['label' => 'Colours', 'value' => 'Red, Blue'],
        ], $this->report()->customFields);
    }

    public function test_only_a_base64_qr_code_is_kept(): void
    {
        $this->assertSame(self::PNG, $this->report()->qrCode);

        $order = $this->sampleOrder();
        $order->trackingNumber->qr_code = '"><img src=x onerror=alert(1)>';

        $this->assertNull($this->report($order)->qrCode);
    }

    public function test_the_file_name_is_the_order_id_made_safe(): void
    {
        $this->assertSame('order_test123', $this->report()->fileName());
        $this->assertSame('a-b', $this->report($this->sampleOrder(['public_id' => '../a b/']))->fileName());
    }

    public function test_relations_that_are_not_loaded_are_never_queried(): void
    {
        // Keys are set, so reading any relation would go to the database.
        $order = $this->model(Order::class, [
            'uuid'                  => 'order-uuid',
            'public_id'             => 'order_bare',
            'company_uuid'          => 'company-uuid',
            'payload_uuid'          => 'payload-uuid',
            'tracking_number_uuid'  => 'tracking-uuid',
            'customer_uuid'         => 'customer-uuid',
            'customer_type'         => Contact::class,
            'driver_assigned_uuid'  => 'driver-uuid',
            'vehicle_assigned_uuid' => 'vehicle-uuid',
            'purchase_rate_uuid'    => 'rate-uuid',
        ]);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $report = $this->report($order);

        $this->assertSame(0, $queries);
        $this->assertSame([[], [], [], [], [], []], [$report->parties, $report->stops, $report->items, $report->charges, $report->activity, $report->customFields]);
        $this->assertNull($report->total);
        $this->assertNull($report->qrCode);
        $this->assertNull($report->detail('Status'));
    }

    public function test_money_is_kept_in_minor_units_until_it_is_shown(): void
    {
        $this->assertSame(19.99, OrderDetailMoney::of(1999, 'usd')->major());
        $this->assertSame('#,##0.00', OrderDetailMoney::of(1999, 'USD')->numberFormat());
        $this->assertSame('JPY 1,500', OrderDetailMoney::of(1500, 'JPY')->format());
        $this->assertSame('#,##0', OrderDetailMoney::of(1500, 'JPY')->numberFormat());
        $this->assertSame('KWD 1.005', OrderDetailMoney::of('1005', 'KWD')->format());
        $this->assertSame('12.34', OrderDetailMoney::of(1234, null)->format());
        $this->assertSame('XQQ 12.34', OrderDetailMoney::of(1234, 'xqq')->format());
        $this->assertNull(OrderDetailMoney::of(null, 'USD'));
        $this->assertNull(OrderDetailMoney::of('n/a', 'USD'));
    }
}
