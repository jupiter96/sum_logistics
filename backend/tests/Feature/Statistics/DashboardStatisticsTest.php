<?php

namespace Tests\Feature\Statistics;

use App\Statistics\StatisticsAccess;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use sum_logistics\Models\User;
use Tests\TestCase;

/**
 * The statistics endpoints on a small SQLite company: Summit (USD), seen from Riyadh (UTC+3)
 * on 7 December 2026, for 1-7 December. Another company's records, deleted records and
 * records just outside the period are seeded beside them and must not count.
 */
class DashboardStatisticsTest extends TestCase
{
    use BuildsStatisticsDatabase;

    private const PERIOD = '?start=2026-12-01&end=2026-12-07&timezone=Asia/Riyadh';

    private string $company;

    /**
     * @var list<string> the sections the fake access check allows
     */
    private array $allowed = ['orders', 'payments', 'invoices', 'users'];

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-07 10:00:00');
        CarbonImmutable::setTestNow('2026-12-07 10:00:00');
        $this->useStatisticsDatabase();
        $this->seedCompany();

        $test = $this;
        $this->app->instance(StatisticsAccess::class, new class ($test) extends StatisticsAccess {
            public function __construct(private DashboardStatisticsTest $test)
            {
            }

            public function allows(?User $user, string $section): bool
            {
                return in_array($section, $this->test->allowedSections(), true);
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function allowedSections(): array
    {
        return $this->allowed;
    }

    private function seedCompany(): void
    {
        $this->company = $this->row('companies', ['public_id' => 'company_summit', 'currency' => 'usd']);
        $other         = $this->row('companies', ['public_id' => 'company_other', 'currency' => 'EUR']);

        // Customers and places.
        $acme    = $this->row('contacts', ['name' => 'Acme Stores']);
        $globex  = $this->row('vendors', ['name' => 'Globex']);
        $shop    = $this->row('places', ['name' => 'Shop B', 'street1' => '9 King Fahd Road', 'city' => 'Riyadh', 'postal_code' => '12211']);
        $depot   = $this->row('places', ['name' => 'Depot', 'country' => 'SA']);
        $payload = $this->row('payloads', ['pickup_uuid' => $depot, 'dropoff_uuid' => $shop]);
        $pickup  = $this->row('payloads', ['pickup_uuid' => $depot]);
        $paid    = $this->row('transactions', ['company_uuid' => $other, 'amount' => 6400, 'currency' => 'usd', 'status' => 'success', 'created_at' => '2025-01-01 00:00:00']);
        $quote   = $this->row('service_quotes', ['amount' => 3500, 'currency' => 'SAR']);
        $rate    = $this->row('purchase_rates', ['service_quote_uuid' => $quote]);

        // Orders. Riyadh's 1 December starts at 30 November 21:00 UTC.
        $order = fn (array $values) => $this->row('orders', $values + ['company_uuid' => $this->company]);
        $order(['public_id' => 'order_done', 'status' => 'completed', 'created_at' => '2026-12-01 06:00:00']);
        $order(['public_id' => 'order_new', 'status' => 'created', 'created_at' => '2026-11-30 22:30:00']);
        $order(['public_id' => 'order_moving', 'status' => 'driver_enroute', 'dispatched' => true, 'created_at' => '2026-12-05 12:00:00', 'customer_uuid' => $globex, 'payload_uuid' => $pickup, 'purchase_rate_uuid' => $rate]);
        $order(['public_id' => 'order_canceled', 'status' => 'canceled', 'created_at' => '2026-12-07 20:30:00', 'customer_uuid' => $acme, 'payload_uuid' => $payload, 'transaction_uuid' => $paid]);
        $order(['public_id' => 'order_tomorrow', 'status' => 'created', 'created_at' => '2026-12-07 21:30:00']);
        $order(['public_id' => 'order_last_week', 'status' => 'completed', 'created_at' => '2026-11-28 10:00:00']);
        $order(['public_id' => 'order_deleted', 'status' => 'created', 'created_at' => '2026-12-02 10:00:00', 'deleted_at' => '2026-12-03 10:00:00']);
        $order(['public_id' => 'order_other_company', 'company_uuid' => $other, 'status' => 'created', 'created_at' => '2026-12-02 10:00:00']);

        // Payments.
        $payment = fn (array $values) => $this->row('transactions', $values + ['company_uuid' => $this->company, 'currency' => 'USD']);
        $payment(['public_id' => 'txn_card', 'status' => 'success', 'amount' => 10000, 'direction' => 'credit', 'payment_method_brand' => 'visa', 'payment_method_last4' => '4242', 'customer_uuid' => $acme, 'created_at' => '2026-12-02 09:00:00']);
        $payment(['public_id' => 'txn_dispatch', 'status' => 'success', 'amount' => 2500, 'type' => 'dispatch', 'gateway' => 'internal', 'payer_uuid' => $globex, 'created_at' => '2026-12-02 10:00:00']);
        $payment(['public_id' => 'txn_refund', 'status' => 'success', 'amount' => 5000, 'direction' => 'debit', 'created_at' => '2026-12-03 09:00:00']);
        $payment(['public_id' => 'txn_failed', 'status' => 'failed', 'amount' => 9900, 'created_at' => '2026-12-03 10:00:00']);
        $payment(['public_id' => 'txn_waiting', 'status' => 'pending', 'amount' => 100, 'currency' => 'EUR', 'created_at' => '2026-12-04 09:00:00']);
        $payment(['public_id' => 'txn_euro', 'status' => 'succeeded', 'amount' => 3000, 'currency' => 'eur', 'created_at' => '2026-12-04 10:00:00']);
        $payment(['public_id' => 'txn_last_week', 'status' => 'success', 'amount' => 4000, 'created_at' => '2026-11-26 10:00:00']);
        $payment(['public_id' => 'txn_reversed', 'status' => 'refunded', 'amount' => 700, 'created_at' => '2026-12-06 10:00:00']);

        // Invoices: "today" is 7 December.
        $invoice = fn (array $values) => $this->row('ledger_invoices', $values + ['company_uuid' => $this->company, 'currency' => 'USD', 'amount_paid' => 0]);
        $invoice(['public_id' => 'inv_paid', 'number' => 'INV-1', 'date' => '2026-12-01', 'due_date' => '2026-12-10', 'total_amount' => 20000, 'amount_paid' => 20000, 'balance' => 0, 'status' => 'paid']);
        $invoice(['public_id' => 'inv_late', 'number' => 'INV-2', 'customer_uuid' => $globex, 'date' => '2026-12-02', 'due_date' => '2026-12-05', 'total_amount' => 15000, 'amount_paid' => 5000, 'balance' => 10000, 'status' => 'sent']);
        $invoice(['public_id' => 'inv_open', 'number' => 'INV-3', 'date' => '2026-12-03', 'due_date' => '2026-12-20', 'total_amount' => 8000, 'balance' => 8000, 'status' => 'sent']);
        $invoice(['public_id' => 'inv_draft', 'number' => 'INV-4', 'date' => '2026-12-04', 'total_amount' => 999, 'balance' => 999, 'status' => 'draft']);
        $invoice(['public_id' => 'inv_void', 'number' => 'INV-5', 'date' => '2026-12-05', 'total_amount' => 7777, 'balance' => 0, 'status' => 'void']);
        $invoice(['public_id' => 'inv_last_week', 'number' => 'INV-0', 'date' => '2026-11-25', 'total_amount' => 10000, 'balance' => 0, 'status' => 'paid']);
        $invoice(['public_id' => 'inv_undated', 'number' => 'INV-6', 'created_at' => '2026-12-06 10:00:00', 'total_amount' => 1000, 'balance' => 1000, 'status' => 'viewed']);
        $invoice(['public_id' => 'inv_euro', 'number' => 'INV-7', 'date' => '2026-12-06', 'total_amount' => 5000, 'balance' => 5000, 'currency' => 'EUR', 'status' => 'sent']);

        // Members.
        $member = function (array $user, array $membership) {
            $uuid = $this->row('users', $user);
            $this->row('company_users', $membership + ['company_uuid' => $this->company, 'user_uuid' => $uuid]);
        };
        $member(['public_id' => 'user_admin', 'name' => 'Olive Ops', 'email' => 'olive@example.com', 'type' => 'admin', 'last_login' => '2026-12-06 10:00:00'], ['status' => 'active', 'created_at' => '2026-11-01 08:00:00']);
        $member(['public_id' => 'user_new', 'name' => 'Nora New', 'type' => 'user'], ['status' => 'active', 'created_at' => '2026-12-02 08:00:00']);
        $member(['public_id' => 'user_driver', 'name' => 'Dana Driver', 'type' => 'driver'], ['status' => 'pending', 'created_at' => '2026-12-07 22:00:00']);
        $member(['public_id' => 'user_away', 'name' => 'Ari Away', 'type' => 'user', 'status' => 'inactive'], ['status' => null, 'created_at' => '2026-11-27 08:00:00']);
        $member(['public_id' => 'user_deleted', 'name' => 'Gone', 'deleted_at' => '2026-12-01 00:00:00'], ['status' => 'active', 'created_at' => '2026-12-03 08:00:00']);
        $member(['public_id' => 'user_left', 'name' => 'Left'], ['status' => 'active', 'created_at' => '2026-12-03 08:00:00', 'deleted_at' => '2026-12-04 00:00:00']);
        $outsider = $this->row('users', ['public_id' => 'user_outsider', 'name' => 'Outsider']);
        $this->row('company_users', ['company_uuid' => $other, 'user_uuid' => $outsider, 'status' => 'active', 'created_at' => '2026-12-03 08:00:00']);
    }

    private function statistics(string $path)
    {
        return $this->withoutMiddleware()->withSession(['company' => $this->company])->getJson('/int/v1/dashboard/statistics' . $path);
    }

    public function test_the_routes_are_console_routes(): void
    {
        $summary = Route::getRoutes()->getByName('dashboard.statistics.summary');
        $records = Route::getRoutes()->getByName('dashboard.statistics.records');

        $this->assertSame('int/v1/dashboard/statistics', $summary->uri());
        $this->assertSame('int/v1/dashboard/statistics/{section}', $records->uri());
        $this->assertContains('sum_logistics.protected', $summary->gatherMiddleware());
        $this->assertContains('sum_logistics.protected', $records->gatherMiddleware());
    }

    public function test_orders_are_counted_on_the_readers_days(): void
    {
        $orders = $this->statistics(self::PERIOD)->assertOk()->json('sections.orders');

        $this->assertSame(4, $orders['total']);
        $this->assertSame(1, $orders['previous']);
        $this->assertSame(300.0, (float) $orders['delta_pct']);
        $this->assertSame(['pending' => 1, 'active' => 1, 'completed' => 1, 'canceled' => 1], array_column($orders['statuses'], 'count', 'key'));
        $this->assertSame('In progress', $orders['statuses'][1]['label']);
        $this->assertSame([2, 0, 0, 0, 1, 0, 1], $orders['series']['created'], 'the order made at 22:30 UTC on 30 November is Riyadh\'s 1 December');
        $this->assertSame([1, 0, 0, 0, 0, 0, 0], $orders['series']['completed']);
    }

    public function test_payments_collected_are_successful_money_in_the_companys_currency(): void
    {
        $payments = $this->statistics(self::PERIOD)->json('sections.payments');

        $this->assertSame('USD', $payments['currency']);
        $this->assertSame(12500, $payments['collected'], 'the refund is a debit and the failed payment is not money');
        $this->assertSame(4000, $payments['previous']);
        $this->assertSame(212.5, (float) $payments['delta_pct']);
        $this->assertSame(7, $payments['count']);
        $this->assertSame([['currency' => 'EUR', 'amount' => 3000]], $payments['other_currencies']);
        $this->assertSame(['success' => 4, 'pending' => 1, 'failed' => 1, 'reversed' => 1], array_column($payments['statuses'], 'count', 'key'), 'no empty "other" group');
        $this->assertSame([0, 12500, 0, 0, 0, 0, 0], $payments['series']['collected']);
    }

    public function test_invoices_are_counted_by_their_date_and_late_ones_are_overdue(): void
    {
        $invoices = $this->statistics(self::PERIOD)->json('sections.invoices');

        $this->assertSame('USD', $invoices['currency']);
        $this->assertSame(44000, $invoices['invoiced'], 'drafts and void invoices are not invoiced');
        $this->assertSame(10000, $invoices['previous']);
        $this->assertSame(340.0, (float) $invoices['delta_pct']);
        $this->assertSame(7, $invoices['count']);
        $this->assertSame(25000, $invoices['paid']);
        $this->assertSame(19000, $invoices['outstanding']);
        $this->assertSame(['count' => 1, 'amount' => 10000], $invoices['overdue']);
        $this->assertSame([['currency' => 'EUR', 'amount' => 5000]], $invoices['other_currencies']);
        $this->assertSame(['draft' => 1, 'open' => 3, 'overdue' => 1, 'paid' => 1, 'void' => 1], array_column($invoices['statuses'], 'count', 'key'));
        $this->assertSame([20000, 15000, 8000, 0, 0, 1000, 0], $invoices['series']['invoiced'], 'an invoice without a date counts on the day it was made');
    }

    public function test_members_are_the_whole_team_with_who_joined_and_signed_in(): void
    {
        $users = $this->statistics(self::PERIOD)->json('sections.users');

        $this->assertSame(4, $users['total'], 'deleted users and memberships, and other companies, are not members');
        $this->assertSame(1, $users['new'], 'the driver joined on Riyadh\'s 8 December');
        $this->assertSame(1, $users['previous']);
        $this->assertSame(0.0, (float) $users['delta_pct']);
        $this->assertSame(1, $users['signed_in']);
        $this->assertSame(['active' => 2, 'pending' => 1, 'inactive' => 1], array_column($users['statuses'], 'count', 'key'));
        $this->assertSame(['user' => 2, 'admin' => 1, 'driver' => 1], array_column($users['types'], 'count', 'key'));
        $this->assertSame('Admin', $users['types'][1]['label']);
        $this->assertSame([0, 1, 0, 0, 0, 0, 0], $users['series']['joined']);
    }

    public function test_the_summary_describes_its_period(): void
    {
        $response = $this->statistics(self::PERIOD)->json();

        $this->assertSame(['start' => '2026-12-01', 'end' => '2026-12-07', 'days' => 7, 'timezone' => 'Asia/Riyadh', 'previous' => ['start' => '2026-11-24', 'end' => '2026-11-30']], $response['period']);
        $this->assertCount(7, $response['dates']);
    }

    public function test_by_default_it_is_the_last_30_days(): void
    {
        $response = $this->statistics('?timezone=Asia/Riyadh')->assertOk()->json();

        $this->assertSame(['2026-11-08', '2026-12-07'], [$response['period']['start'], $response['period']['end']]);
        $this->assertSame(5, $response['sections']['orders']['total'], 'last week\'s order is in it too');
    }

    public function test_sections_the_user_may_not_see_are_left_out(): void
    {
        $this->allowed = ['orders', 'users'];

        $sections = $this->statistics(self::PERIOD)->assertOk()->json('sections');

        $this->assertSame(['orders', 'users'], array_keys($sections));
    }

    public function test_a_page_of_orders_is_newest_first_with_customer_place_and_price(): void
    {
        $response = $this->statistics('/orders' . self::PERIOD . '&per_page=2')->assertOk()->json();

        $this->assertSame(['total' => 4, 'page' => 1, 'per_page' => 2, 'last_page' => 2, 'from' => 1, 'to' => 2, 'section' => 'orders', 'status' => null, 'timezone' => 'Asia/Riyadh'], $response['meta']);
        $this->assertSame([
            'id'         => 'order_canceled',
            'customer'   => 'Acme Stores',
            'place'      => 'Shop B',
            'address'    => '9 King Fahd Road, Riyadh, 12211',
            'date'       => '2026-12-07T23:30:00+03:00',
            'amount'     => 6400,
            'currency'   => 'USD',
            'status'     => 'Canceled',
            'status_key' => 'canceled',
        ], $response['data'][0]);
        $this->assertSame('order_moving', $response['data'][1]['id']);
    }

    public function test_orders_of_one_status_group(): void
    {
        $data = $this->statistics('/orders' . self::PERIOD . '&status=active')->json('data');

        $this->assertCount(1, $data);
        $this->assertSame(['Globex', 'Depot', 'SA', 3500, 'SAR', 'Driver Enroute'], [$data[0]['customer'], $data[0]['place'], $data[0]['address'], $data[0]['amount'], $data[0]['currency'], $data[0]['status']], 'a payload without a drop-off shows its pickup; the price comes from the quote');
    }

    public function test_the_last_page_is_shown_for_a_page_past_the_end(): void
    {
        $meta = $this->statistics('/orders' . self::PERIOD . '&per_page=3&page=9')->json('meta');

        $this->assertSame([2, 4, 4], [$meta['page'], $meta['from'], $meta['to']]);
    }

    public function test_a_page_of_payments(): void
    {
        $data = $this->statistics('/payments' . self::PERIOD . '&status=success')->json('data');

        $this->assertSame(['txn_euro', 'txn_refund', 'txn_dispatch', 'txn_card'], array_column($data, 'id'));
        $this->assertSame(['Visa •••• 4242', 'Acme Stores', 'credit', 'Success'], [$data[3]['method'], $data[3]['customer'], $data[3]['direction'], $data[3]['status']]);
        $this->assertSame(['Dispatch', 'Internal', 'Globex'], [$data[2]['description'], $data[2]['method'], $data[2]['customer']], 'a payer stands in for a customer');
        $this->assertSame(['EUR', 'Succeeded'], [$data[0]['currency'], $data[0]['status']]);
    }

    public function test_a_page_of_invoices(): void
    {
        $data = $this->statistics('/invoices' . self::PERIOD . '&status=overdue')->json('data');

        $this->assertSame([[
            'id'         => 'inv_late',
            'number'     => 'INV-2',
            'customer'   => 'Globex',
            'date'       => '2026-12-02',
            'due_date'   => '2026-12-05',
            'amount'     => 15000,
            'balance'    => 10000,
            'currency'   => 'USD',
            'status'     => 'Overdue',
            'status_key' => 'overdue',
        ]], $data);
    }

    public function test_a_page_of_members_lists_the_whole_team(): void
    {
        $data = $this->statistics('/users' . self::PERIOD)->json('data');

        $this->assertSame(['user_driver', 'user_new', 'user_away', 'user_admin'], array_column($data, 'id'), 'newest member first');
        $this->assertSame(['Olive Ops', 'olive@example.com', 'Admin', '2026-12-06T13:00:00+03:00', 'Active'], [$data[3]['name'], $data[3]['email'], $data[3]['type'], $data[3]['last_login'], $data[3]['status']]);
        $this->assertSame(['inactive', null], [$data[2]['status_key'], $data[1]['last_login']], 'a membership without a status takes the user\'s');
    }

    public function test_records_of_a_section_the_user_may_not_see_are_refused(): void
    {
        $this->allowed = ['orders'];

        $this->statistics('/invoices' . self::PERIOD)->assertStatus(403)->assertJson(['errors' => ['You do not have permission to view these records.']]);
    }

    public function test_bad_queries_are_refused(): void
    {
        $this->statistics('/orders?start=2026-12-01')->assertStatus(422);
        $this->statistics('?start=2026-12-07&end=2026-12-01')->assertStatus(422);
        $this->statistics('?start=2026-1-01&end=2026-12-01')->assertStatus(422);
        $this->statistics('?start=2025-01-01&end=2026-12-01')->assertStatus(422)->assertJson(['errors' => ['The period can be at most 366 days.']]);
        $this->statistics('/orders?status=overdue')->assertStatus(422);
        $this->statistics('/orders?per_page=51')->assertStatus(422);
        $this->statistics('/orders?page=0')->assertStatus(422);
        $this->statistics('/places')->assertStatus(404);
    }

    public function test_a_year_is_allowed(): void
    {
        $this->statistics('?start=2025-12-08&end=2026-12-07&timezone=UTC')->assertOk();
    }

    public function test_without_a_company_nothing_is_read(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->withoutMiddleware()->getJson('/int/v1/dashboard/statistics')->assertStatus(400);
        $this->withoutMiddleware()->getJson('/int/v1/dashboard/statistics/orders')->assertStatus(400);
        $this->assertSame(0, $queries);
    }
}
