<?php

namespace App\Statistics;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use sum_logistics\FleetOps\Models\Order;
use sum_logistics\FleetOps\Models\Payload;
use sum_logistics\FleetOps\Models\Place;
use sum_logistics\FleetOps\Models\PurchaseRate;
use sum_logistics\FleetOps\Models\ServiceQuote;
use sum_logistics\Ledger\Models\Invoice;
use sum_logistics\Models\Transaction;

/**
 * The history lists under the dashboard statistics: a page of a section's records, newest
 * first, optionally of one status group.
 *
 * Orders, payments and invoices are those of the period, like the figures above them; members
 * are all of the company's, since a member list cut by join date would hide most of the team.
 *
 * A page is read in one query; names, places and prices for its rows are then looked up by
 * key, a query per kind, so the list costs the same whatever the company's size.
 */
class StatisticsRecords
{
    public const PER_PAGE = 8;

    public const MAX_PER_PAGE = 50;

    public function __construct(private readonly StatisticsQueries $queries, private readonly DashboardStatistics $statistics)
    {
    }

    public function page(string $section, string $companyUuid, StatisticsPeriod $period, ?string $status, int $page, int $perPage): array
    {
        [$rows, $meta] = match ($section) {
            'orders'   => $this->orders($companyUuid, $period, $status, $page, $perPage),
            'payments' => $this->payments($companyUuid, $period, $status, $page, $perPage),
            'invoices' => $this->invoices($companyUuid, $period, $status, $page, $perPage),
            'users'    => $this->users($companyUuid, $period, $status, $page, $perPage),
        };

        return ['data' => $rows, 'meta' => $meta + ['section' => $section, 'status' => $status, 'timezone' => $period->timezone]];
    }

    private function orders(string $companyUuid, StatisticsPeriod $period, ?string $status, int $page, int $perPage): array
    {
        $orders = $this->statistics->createdIn($this->queries->table(Order::class)->where('company_uuid', $companyUuid), $period);
        $case   = $this->queries->orderStatus($orders);
        $this->onlyStatus($orders, $case, $status);

        [$rows, $meta] = $this->queries->paginate($orders, $page, $perPage, fn (Builder $query) => $query
            ->select(['uuid', 'public_id', 'status', 'created_at', 'customer_uuid', 'payload_uuid', 'transaction_uuid', 'purchase_rate_uuid'])
            ->selectRaw("{$case} as status_key")
            ->orderByDesc('created_at')
            ->orderByDesc('public_id'));

        $names  = $this->queries->names($rows->pluck('customer_uuid')->all());
        $places = $this->dropoffs($rows);
        $prices = $this->prices($rows);

        return [$rows->map(fn ($order) => [
            'id'         => $order->public_id,
            'customer'   => $names[$order->customer_uuid] ?? null,
            'place'      => $places[$order->payload_uuid]['name'] ?? null,
            'address'    => $places[$order->payload_uuid]['address'] ?? null,
            'date'       => $period->localTime($order->created_at),
            'amount'     => $prices[$order->uuid]['amount'] ?? null,
            'currency'   => $prices[$order->uuid]['currency'] ?? null,
            'status'     => $this->queries->headline($order->status) ?? StatisticsQueries::STATUSES['orders'][$order->status_key],
            'status_key' => $order->status_key,
        ])->all(), $meta];
    }

    private function payments(string $companyUuid, StatisticsPeriod $period, ?string $status, int $page, int $perPage): array
    {
        $payments = $this->statistics->createdIn($this->queries->table(Transaction::class)->where('company_uuid', $companyUuid), $period);
        $case     = $this->queries->paymentStatus($payments);
        $this->onlyStatus($payments, $case, $status);

        [$rows, $meta] = $this->queries->paginate($payments, $page, $perPage, fn (Builder $query) => $query
            ->select(['public_id', 'description', 'type', 'status', 'amount', 'currency', 'gateway', 'payment_method', 'payment_method_brand', 'payment_method_last4', 'customer_uuid', 'payer_uuid', 'direction', 'created_at'])
            ->selectRaw("{$case} as status_key")
            ->orderByDesc('created_at')
            ->orderByDesc('public_id'));

        $names = $this->queries->names(array_merge($rows->pluck('customer_uuid')->all(), $rows->pluck('payer_uuid')->all()));

        return [$rows->map(fn ($payment) => [
            'id'          => $payment->public_id,
            'description' => $payment->description ?: $this->queries->headline($payment->type),
            'customer'    => $names[$payment->customer_uuid] ?? $names[$payment->payer_uuid] ?? null,
            'method'      => $this->method($payment),
            'direction'   => $payment->direction,
            'date'        => $period->localTime($payment->created_at),
            'amount'      => $payment->amount === null ? null : (int) $payment->amount,
            'currency'    => $payment->currency ? strtoupper($payment->currency) : null,
            'status'      => $this->queries->headline($payment->status) ?? StatisticsQueries::STATUSES['payments'][$payment->status_key],
            'status_key'  => $payment->status_key,
        ])->all(), $meta];
    }

    private function invoices(string $companyUuid, StatisticsPeriod $period, ?string $status, int $page, int $perPage): array
    {
        $invoices = $this->statistics->datedIn($this->queries->table(Invoice::class)->where('company_uuid', $companyUuid), $period);
        $case     = $this->queries->invoiceStatus($invoices, $period->today());
        $date     = $this->queries->invoiceDate($invoices);
        $this->onlyStatus($invoices, $case, $status);

        [$rows, $meta] = $this->queries->paginate($invoices, $page, $perPage, fn (Builder $query) => $query
            ->select(['public_id', 'number', 'customer_uuid', 'due_date', 'total_amount', 'balance', 'currency'])
            ->selectRaw("{$date} as invoice_date, {$case} as status_key")
            ->orderByRaw("{$date} DESC")
            ->orderByDesc('created_at'));

        $names = $this->queries->names($rows->pluck('customer_uuid')->all());

        return [$rows->map(fn ($invoice) => [
            'id'         => $invoice->public_id,
            'number'     => $invoice->number,
            'customer'   => $names[$invoice->customer_uuid] ?? null,
            'date'       => $invoice->invoice_date ? substr((string) $invoice->invoice_date, 0, 10) : null,
            'due_date'   => $invoice->due_date ? substr((string) $invoice->due_date, 0, 10) : null,
            'amount'     => $invoice->total_amount === null ? null : (int) $invoice->total_amount,
            'balance'    => $invoice->balance === null ? null : (int) $invoice->balance,
            'currency'   => $invoice->currency ? strtoupper($invoice->currency) : null,
            'status'     => StatisticsQueries::STATUSES['invoices'][$invoice->status_key],
            'status_key' => $invoice->status_key,
        ])->all(), $meta];
    }

    private function users(string $companyUuid, StatisticsPeriod $period, ?string $status, int $page, int $perPage): array
    {
        $members = $this->statistics->members($companyUuid);
        $case    = $this->queries->memberStatus($members);
        $this->onlyStatus($members, $case, $status);

        [$rows, $meta] = $this->queries->paginate($members, $page, $perPage, fn (Builder $query) => $query
            ->select(['u.public_id', 'u.name', 'u.email', 'u.phone', 'u.type', 'u.last_login', 'cu.created_at as joined_at'])
            ->selectRaw("{$case} as status_key")
            ->orderByDesc('cu.created_at')
            ->orderBy('u.name'));

        return [$rows->map(fn ($member) => [
            'id'         => $member->public_id,
            'name'       => $member->name,
            'email'      => $member->email,
            'phone'      => $member->phone,
            'type'       => $this->queries->headline($member->type) ?? 'User',
            'joined'     => $period->localTime($member->joined_at),
            'last_login' => $period->localTime($member->last_login),
            'status'     => StatisticsQueries::STATUSES['users'][$member->status_key],
            'status_key' => $member->status_key,
        ])->all(), $meta];
    }

    private function onlyStatus(Builder $query, string $case, ?string $status): void
    {
        if ($status !== null) {
            $query->whereRaw("({$case}) = ?", [$status]);
        }
    }

    /**
     * The drop-off place of each order's payload (or its pickup, when it has no drop-off).
     *
     * @return array<string, array{name: ?string, address: ?string}> payload uuid => place
     */
    private function dropoffs(Collection $orders): array
    {
        $payloads = $orders->pluck('payload_uuid')->filter()->unique()->values()->all();
        if (!$payloads) {
            return [];
        }

        $payloads = $this->queries->table(Payload::class)->whereIn('uuid', $payloads)->get(['uuid', 'pickup_uuid', 'dropoff_uuid']);
        $places   = $this->queries->table(Place::class)
            ->whereIn('uuid', $payloads->flatMap(fn ($payload) => [$payload->dropoff_uuid, $payload->pickup_uuid])->filter()->unique()->values()->all())
            ->get(['uuid', 'name', 'street1', 'city', 'province', 'postal_code', 'country'])
            ->keyBy('uuid');

        $result = [];
        foreach ($payloads as $payload) {
            $place = $places[$payload->dropoff_uuid] ?? $places[$payload->pickup_uuid] ?? null;
            if ($place) {
                $address                 = implode(', ', array_filter([$place->street1, $place->city, $place->province, $place->postal_code], fn ($part) => $part !== null && $part !== ''));
                $result[$payload->uuid]  = ['name' => $place->name ?: null, 'address' => $address !== '' ? $address : ($place->country ?: null)];
            }
        }

        return $result;
    }

    /**
     * What each order costs: its transaction's amount, else the quote it was bought with.
     *
     * @return array<string, array{amount: int, currency: ?string}> order uuid => price
     */
    private function prices(Collection $orders): array
    {
        $transactions = $this->lookup(Transaction::class, $orders->pluck('transaction_uuid')->all(), ['uuid', 'amount', 'currency']);
        $rates        = $this->lookup(PurchaseRate::class, $orders->pluck('purchase_rate_uuid')->all(), ['uuid', 'service_quote_uuid']);
        $quotes       = $this->lookup(ServiceQuote::class, $rates->pluck('service_quote_uuid')->all(), ['uuid', 'amount', 'currency']);

        $prices = [];
        foreach ($orders as $order) {
            $source = $transactions[$order->transaction_uuid] ?? $quotes[$rates[$order->purchase_rate_uuid]->service_quote_uuid ?? null] ?? null;
            if ($source && $source->amount !== null) {
                $prices[$order->uuid] = ['amount' => (int) $source->amount, 'currency' => $source->currency ? strtoupper($source->currency) : null];
            }
        }

        return $prices;
    }

    private function lookup(string $model, array $uuids, array $columns): Collection
    {
        $uuids = array_values(array_unique(array_filter($uuids)));

        return $uuids ? $this->queries->table($model)->whereIn('uuid', $uuids)->get($columns)->keyBy('uuid') : collect();
    }

    private function method(object $payment): ?string
    {
        if ($payment->payment_method_last4) {
            return trim(($this->queries->headline($payment->payment_method_brand) ?? 'Card') . ' •••• ' . $payment->payment_method_last4);
        }

        return $this->queries->headline($payment->payment_method) ?? $this->queries->headline($payment->gateway);
    }
}
