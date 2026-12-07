<?php

namespace App\Statistics;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use sum_logistics\FleetOps\Models\Contact;
use sum_logistics\FleetOps\Models\Vendor;
use sum_logistics\Models\User;

/**
 * The SQL the dashboard statistics share: how records are grouped into statuses, how
 * timestamps become daily series, and how names are looked up for a page of records.
 *
 * Queries go through each model's own connection and table, so a sandbox session reads the
 * sandbox database, but they are plain query builders: the statistics read thousands of rows
 * as a handful of aggregates and never hydrate models.
 */
class StatisticsQueries
{
    /**
     * Status groups, in the order the dashboard shows them, with their labels.
     */
    public const STATUSES = [
        'orders'   => ['pending' => 'Pending', 'active' => 'In progress', 'completed' => 'Completed', 'canceled' => 'Canceled'],
        'payments' => ['success' => 'Successful', 'pending' => 'Pending', 'failed' => 'Failed', 'reversed' => 'Refunded or reversed', 'other' => 'Other'],
        'invoices' => ['draft' => 'Draft', 'open' => 'Open', 'overdue' => 'Overdue', 'paid' => 'Paid', 'void' => 'Void'],
        'users'    => ['active' => 'Active', 'pending' => 'Pending', 'inactive' => 'Inactive'],
    ];

    /**
     * FleetOps order statuses. Any other status (an order config's own activity codes, say)
     * counts as in progress once the order is dispatched or started, and as pending before.
     */
    public const ORDER_COMPLETED = ['completed', 'delivered'];

    public const ORDER_CANCELED = ['canceled', 'cancelled', 'failed', 'expired'];

    public const ORDER_ACTIVE = ['dispatched', 'driver_enroute', 'enroute', 'started', 'in_progress', 'arrived', 'picked_up'];

    /**
     * Transaction statuses (core Transaction::STATUS_* and what payment gateways report).
     */
    public const PAYMENT_SUCCESS = ['success', 'succeeded', 'paid', 'completed', 'settled'];

    public const PAYMENT_PENDING = ['pending', 'processing', 'requires_action', 'authorized'];

    public const PAYMENT_FAILED = ['failed', 'declined', 'error'];

    public const PAYMENT_REVERSED = ['reversed', 'refunded', 'partially_refunded', 'voided', 'void', 'cancelled', 'canceled', 'expired'];

    /**
     * A query on a model's table, without its soft-deleted rows.
     *
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model
     */
    public function table(string $model, ?string $alias = null): Builder
    {
        $instance = new $model();
        $table    = $instance->getTable();

        return $instance->getConnection()
            ->table($alias ? "{$table} as {$alias}" : $table)
            ->whereNull(($alias ?? $table) . '.deleted_at');
    }

    /**
     * @param class-string<\Illuminate\Database\Eloquent\Model> $model
     */
    public function tableName(string $model): string
    {
        return (new $model())->getTable();
    }

    /**
     * SQL that sorts an order into one of STATUSES['orders'].
     */
    public function orderStatus(Builder $query, string $prefix = ''): string
    {
        $status     = $this->lower($query, $prefix . 'status');
        $dispatched = $this->wrap($query, $prefix . 'dispatched');
        $started    = $this->wrap($query, $prefix . 'started');

        return 'CASE'
            . " WHEN {$status} IN (" . $this->list(self::ORDER_COMPLETED) . ") THEN 'completed'"
            . " WHEN {$status} IN (" . $this->list(self::ORDER_CANCELED) . ") THEN 'canceled'"
            . " WHEN {$dispatched} = 1 OR {$started} = 1 OR {$status} IN (" . $this->list(self::ORDER_ACTIVE) . ") THEN 'active'"
            . " ELSE 'pending' END";
    }

    /**
     * SQL that sorts a transaction into one of STATUSES['payments'].
     */
    public function paymentStatus(Builder $query): string
    {
        $status = $this->lower($query, 'status');

        return 'CASE'
            . " WHEN {$status} IN (" . $this->list(self::PAYMENT_SUCCESS) . ") THEN 'success'"
            . " WHEN {$status} IN (" . $this->list(self::PAYMENT_PENDING) . ") THEN 'pending'"
            . " WHEN {$status} IN (" . $this->list(self::PAYMENT_FAILED) . ") THEN 'failed'"
            . " WHEN {$status} IN (" . $this->list(self::PAYMENT_REVERSED) . ") THEN 'reversed'"
            . " ELSE 'other' END";
    }

    /**
     * SQL that sorts an invoice into one of STATUSES['invoices']. An unpaid invoice whose due
     * date has passed is overdue whatever its stored status says: Ledger only marks them in a
     * scheduled job, which may not have run today.
     */
    public function invoiceStatus(Builder $query, string $today): string
    {
        $status = $this->lower($query, 'status');
        $due    = $this->wrap($query, 'due_date');

        return 'CASE'
            . " WHEN {$status} = 'paid' THEN 'paid'"
            . " WHEN {$status} IN ('void', 'cancelled', 'canceled') THEN 'void'"
            . " WHEN {$status} = 'draft' THEN 'draft'"
            . " WHEN {$status} = 'overdue' OR ({$due} IS NOT NULL AND DATE({$due}) < " . $this->quote($today) . ") THEN 'overdue'"
            . " ELSE 'open' END";
    }

    /**
     * The day an invoice belongs to: its own date, or the day it was made when it has none.
     */
    public function invoiceDate(Builder $query): string
    {
        return 'DATE(COALESCE(' . $this->wrap($query, 'date') . ', ' . $this->wrap($query, 'created_at') . '))';
    }

    /**
     * SQL that sorts a company member into one of STATUSES['users'].
     */
    public function memberStatus(Builder $query): string
    {
        $status = 'LOWER(COALESCE(' . $this->wrap($query, 'cu.status') . ', ' . $this->wrap($query, 'u.status') . '))';

        return 'CASE'
            . " WHEN {$status} = 'active' THEN 'active'"
            . " WHEN {$status} IN ('pending', 'invited') THEN 'pending'"
            . " ELSE 'inactive' END";
    }

    /**
     * Counts by status group, every group of the section listed (zero when it has none) except
     * an empty "other".
     *
     * @return list<array{key: string, label: string, count: int}>
     */
    public function statusCounts(Builder $query, string $section, string $case): array
    {
        $counts = (clone $query)
            ->selectRaw("{$case} as status_key, COUNT(*) as aggregate")
            ->groupByRaw($case)
            ->pluck('aggregate', 'status_key');

        $statuses = [];
        foreach (self::STATUSES[$section] as $key => $label) {
            $count = (int) ($counts[$key] ?? 0);
            if ($key === 'other' && $count === 0) {
                continue;
            }

            $statuses[] = ['key' => $key, 'label' => $label, 'count' => $count];
        }

        return $statuses;
    }

    /**
     * An aggregate per day of the period, from a timestamp stored in UTC.
     *
     * Rows are grouped by UTC hour in SQL, so at most 24 rows a day come back, and each hour
     * is put on the reader's day here, where the time zone rules are.
     *
     * @return list<int>
     */
    public function daily(Builder $query, string $column, string $aggregate, StatisticsPeriod $period): array
    {
        $bucket = $this->hourBucket($query, $column, $period->bucketShiftMinutes());
        $rows   = (clone $query)
            ->selectRaw("{$bucket} as bucket, {$aggregate} as aggregate")
            ->groupByRaw($bucket)
            ->get();

        $series = $period->emptySeries();
        foreach ($rows as $row) {
            $date = $period->dateOfBucket($row->bucket);
            if (isset($series[$date])) {
                $series[$date] += (int) $row->aggregate;
            }
        }

        return array_values($series);
    }

    /**
     * An aggregate per day of the period, from a column that already holds the day.
     *
     * @return list<int>
     */
    public function dailyByDate(Builder $query, string $dateSql, string $aggregate, StatisticsPeriod $period): array
    {
        $rows = (clone $query)
            ->selectRaw("{$dateSql} as day, {$aggregate} as aggregate")
            ->groupByRaw($dateSql)
            ->pluck('aggregate', 'day');

        $series = $period->emptySeries();
        foreach ($rows as $day => $aggregate) {
            $day = substr((string) $day, 0, 10);
            if (isset($series[$day])) {
                $series[$day] += (int) $aggregate;
            }
        }

        return array_values($series);
    }

    /**
     * SQL for the UTC hour of a timestamp, moved by $shiftMinutes, as "Y-m-d H:00:00".
     */
    public function hourBucket(Builder $query, string $column, int $shiftMinutes): string
    {
        $column = $this->wrap($query, $column);

        return match ($query->getConnection()->getDriverName()) {
            'sqlite' => "strftime('%Y-%m-%d %H:00:00', {$column}" . ($shiftMinutes ? ", '+{$shiftMinutes} minutes'" : '') . ')',
            'pgsql'  => "to_char(date_trunc('hour', {$column}" . ($shiftMinutes ? " + interval '{$shiftMinutes} minutes'" : '') . "), 'YYYY-MM-DD HH24:00:00')",
            default  => 'DATE_FORMAT(' . ($shiftMinutes ? "DATE_ADD({$column}, INTERVAL {$shiftMinutes} MINUTE)" : $column) . ", '%Y-%m-%d %H:00:00')",
        };
    }

    /**
     * Sums of an amount per currency, largest first.
     *
     * @return array<string, int> upper-case currency code => amount in minor units
     */
    public function totalsByCurrency(Builder $query, string $amountColumn): array
    {
        $currency = 'UPPER(' . $this->wrap($query, 'currency') . ')';
        $totals   = (clone $query)
            ->selectRaw("{$currency} as currency_code, SUM(" . $this->wrap($query, $amountColumn) . ') as total')
            ->groupByRaw($currency)
            ->pluck('total', 'currency_code')
            ->map(fn ($total) => (int) $total)
            ->filter(fn ($total, $currency) => $currency !== '' && $currency !== null)
            ->sortDesc()
            ->all();

        return $totals;
    }

    /**
     * The currency a money statistic is shown in: the company's own when it has amounts in it
     * (or when there are none at all), else the one with the most money.
     *
     * @param array<string, int> ...$totals
     */
    public function primaryCurrency(?string $companyCurrency, array ...$totals): ?string
    {
        $companyCurrency = $companyCurrency ? strtoupper($companyCurrency) : null;
        $sums            = [];
        foreach ($totals as $set) {
            foreach ($set as $currency => $amount) {
                $sums[$currency] = ($sums[$currency] ?? 0) + abs($amount);
            }
        }

        if (!$sums || ($companyCurrency && isset($sums[$companyCurrency]))) {
            return $companyCurrency ?? array_key_first($sums);
        }

        arsort($sums);

        return array_key_first($sums);
    }

    /**
     * Names of the contacts, vendors and users with the given uuids: FleetOps customers and
     * ledger payers can be any of the three.
     *
     * @return array<string, string> uuid => name
     */
    public function names(array $uuids): array
    {
        $uuids = array_values(array_unique(array_filter($uuids)));
        $names = [];

        foreach ([Contact::class, Vendor::class, User::class] as $model) {
            $missing = array_values(array_diff($uuids, array_keys($names)));
            if (!$missing) {
                break;
            }

            $names += $this->table($model)->whereIn('uuid', $missing)->pluck('name', 'uuid')->filter()->all();
        }

        return $names;
    }

    /**
     * The page of a list, and where it sits in the whole.
     */
    public function paginate(Builder $query, int $page, int $perPage, \Closure $order): array
    {
        $total    = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $page     = min(max(1, $page), $lastPage);
        $rows     = $order($query)->offset(($page - 1) * $perPage)->limit($perPage)->get();

        return [
            $rows,
            [
                'total'     => $total,
                'page'      => $page,
                'per_page'  => $perPage,
                'last_page' => $lastPage,
                'from'      => $total ? ($page - 1) * $perPage + 1 : 0,
                'to'        => $total ? ($page - 1) * $perPage + $rows->count() : 0,
            ],
        ];
    }

    /**
     * The change from $previous to $current in percent, one decimal; null when there was
     * nothing before to compare with.
     */
    public function delta(int|float $current, int|float $previous): ?float
    {
        if ((float) $previous === 0.0) {
            return null;
        }

        return round(($current - $previous) / abs($previous) * 100, 1);
    }

    public function headline(?string $value): ?string
    {
        return $value === null || $value === '' ? null : Str::headline($value);
    }

    public function wrap(Builder $query, string $column): string
    {
        return $query->getGrammar()->wrap($column);
    }

    private function lower(Builder $query, string $column): string
    {
        return 'LOWER(' . $this->wrap($query, $column) . ')';
    }

    /**
     * The constants above as an SQL list. They are fixed lower-case words, never input.
     */
    private function list(array $values): string
    {
        return implode(', ', array_map(fn (string $value) => $this->quote($value), $values));
    }

    private function quote(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
