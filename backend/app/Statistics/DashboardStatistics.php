<?php

namespace App\Statistics;

use Illuminate\Database\Query\Builder;
use sum_logistics\FleetOps\Models\Order;
use sum_logistics\Ledger\Models\Invoice;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\Transaction;
use sum_logistics\Models\User;

/**
 * The figures of the console dashboard's statistics: orders, payments, invoices and members
 * of one company over a period, each with the same figure for the period before and a value
 * per day.
 *
 * Amounts are integers in the currency's minor units, as they are stored. Money is summed in
 * one currency per section (see StatisticsQueries::primaryCurrency()); amounts in others are
 * listed beside it, never added to it.
 */
class DashboardStatistics
{
    public function __construct(private readonly StatisticsQueries $queries)
    {
    }

    /**
     * @param list<string> $sections the sections to compute, keys of StatisticsAccess::SECTIONS
     */
    public function summary(string $companyUuid, StatisticsPeriod $period, array $sections): array
    {
        $companyCurrency = in_array('payments', $sections, true) || in_array('invoices', $sections, true)
            ? $this->queries->table(Company::class)->where('uuid', $companyUuid)->value('currency')
            : null;

        $summary = [];
        foreach ($sections as $section) {
            $summary[$section] = match ($section) {
                'orders'   => $this->orders($companyUuid, $period),
                'payments' => $this->payments($companyUuid, $period, $companyCurrency),
                'invoices' => $this->invoices($companyUuid, $period, $companyCurrency),
                'users'    => $this->users($companyUuid, $period),
            };
        }

        return [
            'period'   => $period->toArray(),
            'dates'    => $period->dates(),
            // An object in JSON even when the user may see no section.
            'sections' => (object) $summary,
        ];
    }

    /**
     * Orders made in the period.
     */
    public function orders(string $companyUuid, StatisticsPeriod $period): array
    {
        $orders   = $this->createdIn($this->queries->table(Order::class)->where('company_uuid', $companyUuid), $period);
        $previous = $this->createdIn($this->queries->table(Order::class)->where('company_uuid', $companyUuid), $period->previous());
        $status   = $this->queries->orderStatus($orders);
        $total    = (clone $orders)->count();
        $before   = $previous->count();

        return [
            'total'     => $total,
            'previous'  => $before,
            'delta_pct' => $this->queries->delta($total, $before),
            'statuses'  => $this->queries->statusCounts($orders, 'orders', $status),
            'series'    => [
                'created'   => $this->queries->daily($orders, 'created_at', 'COUNT(*)', $period),
                'completed' => $this->queries->daily((clone $orders)->whereRaw("({$status}) = 'completed'"), 'created_at', 'COUNT(*)', $period),
            ],
        ];
    }

    /**
     * Transactions made in the period. "Collected" is the money of the successful ones that
     * came in: everything but debits (refunds, payouts, transfers out).
     */
    public function payments(string $companyUuid, StatisticsPeriod $period, ?string $companyCurrency): array
    {
        $payments          = $this->createdIn($this->queries->table(Transaction::class)->where('company_uuid', $companyUuid), $period);
        $previous          = $this->createdIn($this->queries->table(Transaction::class)->where('company_uuid', $companyUuid), $period->previous());
        $collected         = $this->collected($payments);
        $collectedTotals   = $this->queries->totalsByCurrency($collected, 'amount');
        $previousTotals    = $this->queries->totalsByCurrency($this->collected($previous), 'amount');
        $currency          = $this->queries->primaryCurrency($companyCurrency, $collectedTotals, $previousTotals);
        $amount            = $collectedTotals[$currency] ?? 0;
        $before            = $previousTotals[$currency] ?? 0;
        $statuses          = $this->queries->statusCounts($payments, 'payments', $this->queries->paymentStatus($payments));

        return [
            'currency'         => $currency,
            'collected'        => $amount,
            'previous'         => $before,
            'delta_pct'        => $this->queries->delta($amount, $before),
            'count'            => array_sum(array_column($statuses, 'count')),
            'other_currencies' => $this->others($collectedTotals, $currency),
            'statuses'         => $statuses,
            'series'           => [
                'collected' => $currency ? $this->queries->daily($this->inCurrency($collected, $currency), 'created_at', 'SUM(' . $this->queries->wrap($collected, 'amount') . ')', $period) : array_values($period->emptySeries()),
            ],
        ];
    }

    /**
     * Invoices dated in the period. "Invoiced" leaves out drafts and void invoices.
     */
    public function invoices(string $companyUuid, StatisticsPeriod $period, ?string $companyCurrency): array
    {
        $invoices = $this->datedIn($this->queries->table(Invoice::class)->where('company_uuid', $companyUuid), $period);
        $previous = $this->datedIn($this->queries->table(Invoice::class)->where('company_uuid', $companyUuid), $period->previous());
        $today    = $period->today();
        $status   = $this->queries->invoiceStatus($invoices, $today);

        $issued         = (clone $invoices)->whereRaw("({$status}) NOT IN ('draft', 'void')");
        $issuedBefore   = (clone $previous)->whereRaw('(' . $this->queries->invoiceStatus($previous, $today) . ") NOT IN ('draft', 'void')");
        $issuedTotals   = $this->queries->totalsByCurrency($issued, 'total_amount');
        $previousTotals = $this->queries->totalsByCurrency($issuedBefore, 'total_amount');
        $currency       = $this->queries->primaryCurrency($companyCurrency, $issuedTotals, $previousTotals);
        $amount         = $issuedTotals[$currency] ?? 0;
        $before         = $previousTotals[$currency] ?? 0;
        $statuses       = $this->queries->statusCounts($invoices, 'invoices', $status);
        $unpaid         = (clone $invoices)->whereRaw("({$status}) IN ('open', 'overdue')");
        $overdue        = (clone $invoices)->whereRaw("({$status}) = 'overdue'");
        $sum            = fn (Builder $query, string $column) => $currency ? (int) $this->inCurrency($query, $currency)->sum($column) : 0;

        return [
            'currency'         => $currency,
            'invoiced'         => $amount,
            'previous'         => $before,
            'delta_pct'        => $this->queries->delta($amount, $before),
            'count'            => array_sum(array_column($statuses, 'count')),
            'paid'             => $sum(clone $issued, 'amount_paid'),
            'outstanding'      => $sum($unpaid, 'balance'),
            'overdue'          => ['count' => (clone $overdue)->count(), 'amount' => $sum(clone $overdue, 'balance')],
            'other_currencies' => $this->others($issuedTotals, $currency),
            'statuses'         => $statuses,
            'series'           => [
                'invoiced' => $currency ? $this->queries->dailyByDate($this->inCurrency($issued, $currency), $this->queries->invoiceDate($issued), 'SUM(' . $this->queries->wrap($issued, 'total_amount') . ')', $period) : array_values($period->emptySeries()),
            ],
        ];
    }

    /**
     * The company's members: all of them, and those who joined or signed in during the period.
     */
    public function users(string $companyUuid, StatisticsPeriod $period): array
    {
        $members  = $this->members($companyUuid);
        $joined   = $this->createdIn(clone $members, $period, 'cu.created_at');
        $previous = $this->createdIn(clone $members, $period->previous(), 'cu.created_at');
        $type     = 'COALESCE(' . $this->queries->wrap($members, 'u.type') . ", 'user')";
        $new      = (clone $joined)->count();
        $before   = $previous->count();

        $types = (clone $members)
            ->selectRaw("{$type} as type_key, COUNT(*) as aggregate")
            ->groupByRaw($type)
            ->orderByDesc('aggregate')
            ->orderBy('type_key')
            ->get()
            ->map(fn ($row) => ['key' => (string) $row->type_key, 'label' => $this->queries->headline((string) $row->type_key), 'count' => (int) $row->aggregate])
            ->values()
            ->all();

        return [
            'total'     => (clone $members)->count(),
            'new'       => $new,
            'previous'  => $before,
            'delta_pct' => $this->queries->delta($new, $before),
            'signed_in' => (clone $members)->where('u.last_login', '>=', $period->startUtc())->where('u.last_login', '<', $period->endUtc())->count(),
            'statuses'  => $this->queries->statusCounts($members, 'users', $this->queries->memberStatus($members)),
            'types'     => $types,
            'series'    => [
                'joined' => $this->queries->daily($joined, 'cu.created_at', 'COUNT(*)', $period),
            ],
        ];
    }

    /**
     * Members of a company, as company_users "cu" joined to users "u".
     */
    public function members(string $companyUuid): Builder
    {
        return $this->queries->table(CompanyUser::class, 'cu')
            ->join($this->queries->tableName(User::class) . ' as u', 'u.uuid', '=', 'cu.user_uuid')
            ->whereNull('u.deleted_at')
            ->where('cu.company_uuid', $companyUuid);
    }

    public function createdIn(Builder $query, StatisticsPeriod $period, string $column = 'created_at'): Builder
    {
        return $query->where($column, '>=', $period->startUtc())->where($column, '<', $period->endUtc());
    }

    public function datedIn(Builder $query, StatisticsPeriod $period): Builder
    {
        $date = $this->queries->invoiceDate($query);

        return $query->whereRaw("{$date} >= ?", [$period->firstDate()])->whereRaw("{$date} <= ?", [$period->lastDate()]);
    }

    private function collected(Builder $payments): Builder
    {
        $status = 'LOWER(' . $this->queries->wrap($payments, 'status') . ')';
        $list   = implode(', ', array_fill(0, count(StatisticsQueries::PAYMENT_SUCCESS), '?'));

        return (clone $payments)
            ->whereRaw("{$status} IN ({$list})", StatisticsQueries::PAYMENT_SUCCESS)
            ->where(fn (Builder $query) => $query->whereNull('direction')->orWhere('direction', '!=', 'debit'));
    }

    private function inCurrency(Builder $query, string $currency): Builder
    {
        return (clone $query)->whereRaw('UPPER(' . $this->queries->wrap($query, 'currency') . ') = ?', [$currency]);
    }

    /**
     * @param array<string, int> $totals
     *
     * @return list<array{currency: string, amount: int}>
     */
    private function others(array $totals, ?string $currency): array
    {
        unset($totals[$currency]);

        return array_map(fn ($code, $amount) => ['currency' => (string) $code, 'amount' => $amount], array_keys($totals), array_values($totals));
    }
}
