<?php

namespace Tests\Unit\Statistics;

use App\Statistics\StatisticsQueries;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\MySqlGrammar;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use PHPUnit\Framework\TestCase;

/**
 * The SQL written for MySQL, which production runs; the feature test runs it on SQLite.
 */
class StatisticsQueriesTest extends TestCase
{
    private StatisticsQueries $queries;

    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = new StatisticsQueries();
    }

    private function mysql(): Builder
    {
        return new Builder(new Connection(fn () => null, '', '', ['driver' => 'mysql']), new MySqlGrammar());
    }

    public function test_hourly_buckets_in_mysql(): void
    {
        $this->assertSame("DATE_FORMAT(`created_at`, '%Y-%m-%d %H:00:00')", $this->queries->hourBucket($this->mysql(), 'created_at', 0));
        $this->assertSame("DATE_FORMAT(DATE_ADD(`cu`.`created_at`, INTERVAL 30 MINUTE), '%Y-%m-%d %H:00:00')", $this->queries->hourBucket($this->mysql(), 'cu.created_at', 30));
    }

    public function test_hourly_buckets_in_postgres(): void
    {
        $query = new Builder(new Connection(fn () => null, '', '', ['driver' => 'pgsql']), new PostgresGrammar());

        $this->assertSame("to_char(date_trunc('hour', \"created_at\" + interval '45 minutes'), 'YYYY-MM-DD HH24:00:00')", $this->queries->hourBucket($query, 'created_at', 45));
    }

    public function test_status_groups_in_mysql(): void
    {
        $orders = $this->queries->orderStatus($this->mysql());
        $this->assertStringStartsWith("CASE WHEN LOWER(`status`) IN ('completed', 'delivered') THEN 'completed'", $orders);
        $this->assertStringContainsString("WHEN `dispatched` = 1 OR `started` = 1 OR LOWER(`status`) IN ('dispatched',", $orders);
        $this->assertStringEndsWith("ELSE 'pending' END", $orders);

        $invoices = $this->queries->invoiceStatus($this->mysql(), '2026-12-07');
        $this->assertStringContainsString("WHEN LOWER(`status`) = 'overdue' OR (`due_date` IS NOT NULL AND DATE(`due_date`) < '2026-12-07') THEN 'overdue'", $invoices);
        $this->assertSame('DATE(COALESCE(`date`, `created_at`))', $this->queries->invoiceDate($this->mysql()));

        $this->assertStringContainsString("LOWER(COALESCE(`cu`.`status`, `u`.`status`))", $this->queries->memberStatus($this->mysql()));
        $this->assertStringContainsString("THEN 'reversed' ELSE 'other' END", $this->queries->paymentStatus($this->mysql()));
    }

    public function test_money_is_shown_in_the_companys_currency_when_it_has_amounts_in_it(): void
    {
        $this->assertSame('USD', $this->queries->primaryCurrency('usd', ['EUR' => 9000, 'USD' => 10]));
        $this->assertSame('USD', $this->queries->primaryCurrency('USD', [], ['USD' => 10]), 'an amount in the previous period counts');
        $this->assertSame('USD', $this->queries->primaryCurrency('USD', []), 'with no money at all');
        $this->assertSame('EUR', $this->queries->primaryCurrency('USD', ['SAR' => 50, 'EUR' => 9000]), 'else the currency with the most');
        $this->assertSame('EUR', $this->queries->primaryCurrency(null, ['EUR' => 1]));
        $this->assertNull($this->queries->primaryCurrency(null, []));
    }

    public function test_changes_are_percentages_against_the_previous_period(): void
    {
        $this->assertSame(25.0, $this->queries->delta(125, 100));
        $this->assertSame(-33.3, $this->queries->delta(2, 3));
        $this->assertSame(0.0, $this->queries->delta(4, 4));
        $this->assertNull($this->queries->delta(5, 0), 'nothing to compare with');
    }

    public function test_headlines(): void
    {
        $this->assertSame('Driver Enroute', $this->queries->headline('driver_enroute'));
        $this->assertNull($this->queries->headline(''));
        $this->assertNull($this->queries->headline(null));
    }
}
