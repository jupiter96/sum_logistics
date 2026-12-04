<?php

namespace App\Exports\OrderDetail;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use sum_logistics\FleetOps\Models\Order;

/**
 * What the order detail PDF and Excel file show, read from an order loaded by OrderDetailLoader.
 *
 * Both files are built from this one object, so they always show the same thing. It only reads
 * relations that are already loaded and never queries: a relation the loader did not load reads
 * as missing. Dates are moved into the reader's time zone here; amounts stay OrderDetailMoney
 * until a renderer formats them.
 */
final class OrderDetailReport
{
    /**
     * @param list<array{0: string, 1: mixed}>                                                                                   $details      label, then a string, CarbonImmutable or null
     * @param list<array{role: string, name: ?string, phone: ?string, email: ?string, reference: ?string}>                          $parties
     * @param list<array{stop: string, name: ?string, address: ?string, phone: ?string, status: ?string, tracking_number: ?string}> $stops
     * @param list<array<string, mixed>>                                                                                          $items        see items()
     * @param list<array{description: ?string, code: ?string, amount: ?OrderDetailMoney}>                                         $charges
     * @param list<array{time: ?CarbonImmutable, status: ?string, details: ?string, code: ?string, location: ?string}>             $activity
     * @param list<array{label: string, value: ?string}>                                                                          $customFields
     */
    public function __construct(
        public readonly string $orderId,
        public readonly ?string $companyName,
        public readonly string $timezone,
        public readonly CarbonImmutable $generatedAt,
        public readonly array $details,
        public readonly array $parties,
        public readonly array $stops,
        public readonly array $items,
        public readonly array $charges,
        public readonly ?OrderDetailMoney $total,
        public readonly array $activity,
        public readonly array $customFields,
        public readonly ?string $notes,
        public readonly ?string $qrCode,
    ) {
    }

    public static function fromOrder(Order $order, string $timezone, ?\DateTimeInterface $generatedAt = null): self
    {
        $trackingNumber = self::loaded($order, 'trackingNumber');
        $quote          = self::loaded($order, 'purchaseRate.serviceQuote');

        return new self(
            orderId: (string) ($order->public_id ?? $order->uuid),
            companyName: self::text(data_get(self::loaded($order, 'company'), 'name')),
            timezone: $timezone,
            generatedAt: CarbonImmutable::instance($generatedAt ?? now())->setTimezone($timezone),
            details: self::details($order, $timezone),
            parties: self::parties($order),
            stops: self::stops(self::loaded($order, 'payload')),
            items: self::items(self::loaded($order, 'payload.entities')),
            charges: self::charges($quote),
            total: $quote
                ? OrderDetailMoney::of($quote->amount, $quote->currency)
                : OrderDetailMoney::of(data_get(self::loaded($order, 'transaction'), 'amount'), data_get(self::loaded($order, 'transaction'), 'currency')),
            activity: self::activity(self::loaded($order, 'trackingStatuses'), $timezone),
            customFields: self::customFields(self::loaded($order, 'customFieldValues')),
            notes: self::text($order->notes),
            qrCode: self::base64Image(data_get($trackingNumber, 'qr_code')),
        );
    }

    /**
     * The file name for a download, without the extension: the order's public id.
     */
    public function fileName(): string
    {
        $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->orderId);

        return trim((string) $name, '-') ?: 'order';
    }

    /**
     * A detail row's value by its label, for callers that only need one.
     */
    public function detail(string $label): mixed
    {
        foreach ($this->details as [$name, $value]) {
            if ($name === $label) {
                return $value;
            }
        }

        return null;
    }

    private static function details(Order $order, string $timezone): array
    {
        return [
            ['Order ID', self::text($order->public_id)],
            ['Internal ID', self::text($order->internal_id)],
            ['Tracking number', self::text(data_get(self::loaded($order, 'trackingNumber'), 'tracking_number'))],
            ['Status', self::headline($order->status)],
            ['Type', self::text(data_get(self::loaded($order, 'orderConfig'), 'name')) ?? self::headline($order->type)],
            ['Service', self::text(data_get(self::loaded($order, 'purchaseRate.serviceQuote.serviceRate'), 'service_name'))],
            ['Created', self::date($order->created_at, $timezone)],
            ['Created by', self::text(data_get(self::loaded($order, 'createdBy'), 'name'))],
            ['Scheduled for', self::date($order->scheduled_at, $timezone)],
            ['Dispatched', self::date($order->dispatched_at, $timezone)],
            ['Started', self::date($order->started_at, $timezone)],
            ['Last updated', self::date($order->updated_at, $timezone)],
            ['Proof of delivery', self::proofOfDelivery($order)],
            ['Distance', self::distance($order->distance)],
            ['Estimated time', self::duration($order->time)],
        ];
    }

    private static function parties(Order $order): array
    {
        $parties = [];

        foreach (['Customer' => 'customer', 'Facilitator' => 'facilitator'] as $role => $relation) {
            $party = self::loaded($order, $relation);
            if ($party instanceof Model) {
                $parties[] = self::party($role, $party->name, $party->phone, $party->email, $party->public_id);
            }
        }

        $driver = self::loaded($order, 'driverAssigned');
        if ($driver instanceof Model) {
            // Name, phone and email come from the driver's user; OrderDetailLoader loads it.
            $parties[] = self::party('Driver', $driver->name, $driver->phone, $driver->email, $driver->public_id);
        }

        $vehicle = self::loaded($order, 'vehicleAssigned');
        if ($vehicle instanceof Model) {
            $parties[] = self::party('Vehicle', $vehicle->display_name, null, null, $vehicle->plate_number);
        }

        return $parties;
    }

    private static function party(string $role, mixed $name, mixed $phone, mixed $email, mixed $reference): array
    {
        return [
            'role'      => $role,
            'name'      => self::text($name),
            'phone'     => self::text($phone),
            'email'     => self::text($email),
            'reference' => self::text($reference),
        ];
    }

    /**
     * Pickup, the waypoints in route order, dropoff and return; a stop the order does not have is left out.
     */
    private static function stops(?Model $payload): array
    {
        $stops = [];

        if ($pickup = self::loaded($payload, 'pickup')) {
            $stops[] = self::stop('Pickup', $pickup);
        }

        $markers = Collection::wrap(self::loaded($payload, 'waypointMarkers'))->sortBy('order')->values();
        foreach ($markers as $index => $marker) {
            $stops[] = self::stop('Stop ' . ($index + 1), self::loaded($marker, 'place'), $marker);
        }

        if ($dropoff = self::loaded($payload, 'dropoff')) {
            $stops[] = self::stop('Dropoff', $dropoff);
        }

        if ($return = self::loaded($payload, 'return')) {
            $stops[] = self::stop('Return', $return);
        }

        return $stops;
    }

    private static function stop(string $label, ?Model $place, ?Model $waypoint = null): array
    {
        return [
            'stop'            => $label,
            'name'            => self::text(data_get($place, 'name')),
            'address'         => self::address($place),
            'phone'           => self::text(data_get($place, 'phone')),
            'status'          => self::text(data_get(self::loaded($waypoint, 'trackingNumber.status'), 'status')),
            'tracking_number' => self::text(data_get(self::loaded($waypoint, 'trackingNumber'), 'tracking_number')),
        ];
    }

    /**
     * Street to country on one line, each part once, in the case it was entered in.
     */
    private static function address(?Model $place): ?string
    {
        if (!$place) {
            return null;
        }

        $parts = [];
        foreach (['street1', 'street2', 'neighborhood', 'district', 'city', 'province', 'postal_code'] as $key) {
            $parts[] = self::text($place->getAttribute($key));
        }
        $parts[] = self::text($place->country_name) ?? self::text($place->getAttribute('country'));

        $parts = array_values(array_unique(array_filter($parts, fn ($part) => $part !== null)));

        return $parts ? implode(', ', $parts) : null;
    }

    private static function items(mixed $entities): array
    {
        return Collection::wrap($entities)->values()->map(function (Model $entity) {
            $currency = $entity->currency;

            return [
                'name'            => self::text($entity->name),
                'type'            => self::headline($entity->getAttribute('type')),
                'sku'             => self::text($entity->sku),
                'internal_id'     => self::text($entity->internal_id),
                'description'     => self::text($entity->description),
                'weight'          => self::number($entity->weight),
                'weight_unit'     => self::text($entity->weight_unit),
                'length'          => self::number($entity->length),
                'width'           => self::number($entity->width),
                'height'          => self::number($entity->height),
                'dimensions_unit' => self::text($entity->dimensions_unit),
                'declared_value'  => OrderDetailMoney::of($entity->declared_value, $currency),
                'price'           => OrderDetailMoney::of($entity->price, $currency),
                'currency'        => self::text($currency),
                'destination'     => self::text(data_get(self::loaded($entity, 'destination'), 'name')) ?? self::address(self::loaded($entity, 'destination')),
            ];
        })->all();
    }

    /**
     * The service quote's line items. An item without a currency is in the quote's currency.
     */
    private static function charges(?Model $quote): array
    {
        return Collection::wrap(self::loaded($quote, 'items'))->values()->map(fn (Model $item) => [
            'description' => self::text($item->details),
            'code'        => self::text($item->code),
            'amount'      => OrderDetailMoney::of($item->amount, $item->currency ?: $quote->currency),
        ])->all();
    }

    /**
     * Oldest first, the way the order happened.
     */
    private static function activity(mixed $statuses, string $timezone): array
    {
        return Collection::wrap($statuses)
            ->sortBy(fn (Model $status) => $status->created_at?->getTimestamp() ?? 0)
            ->values()
            ->map(fn (Model $status) => [
                'time'     => self::date($status->created_at, $timezone),
                'status'   => self::text($status->status),
                'details'  => self::text($status->details),
                'code'     => self::text($status->code),
                'location' => self::joined([$status->city, $status->province, $status->postal_code, $status->country]),
            ])
            ->all();
    }

    private static function customFields(mixed $values): array
    {
        return Collection::wrap($values)
            ->sortBy(fn (Model $value) => data_get(self::loaded($value, 'customField'), 'order') ?? PHP_INT_MAX)
            ->values()
            ->map(function (Model $value) {
                $field = self::loaded($value, 'customField');

                return [
                    'label' => self::text(data_get($field, 'label')) ?? self::text(data_get($field, 'name')) ?? 'Custom field',
                    'value' => self::customFieldValue($value->getAttribute('value')),
                ];
            })
            ->all();
    }

    /**
     * Values of multi-choice fields are stored as JSON lists; show them as "a, b".
     */
    private static function customFieldValue(mixed $value): ?string
    {
        if (is_string($value) && str_starts_with(ltrim($value), '[')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $value = $decoded;
            }
        }

        if (is_array($value)) {
            return self::joined(array_map(fn ($part) => is_scalar($part) ? (string) $part : json_encode($part), $value));
        }

        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }

        return self::text(is_scalar($value) ? (string) $value : null);
    }

    private static function proofOfDelivery(Order $order): string
    {
        if (!$order->pod_required) {
            return 'Not required';
        }

        $method = self::headline($order->pod_method);

        return $method ? "Required ({$method})" : 'Required';
    }

    /**
     * FleetOps stores route distance in metres.
     */
    private static function distance(mixed $metres): ?string
    {
        if (!is_numeric($metres) || $metres <= 0) {
            return null;
        }

        if ($metres < 1000) {
            return number_format((float) $metres) . ' m';
        }

        return number_format($metres / 1000, 1) . ' km';
    }

    /**
     * FleetOps stores route time in seconds.
     */
    private static function duration(mixed $seconds): ?string
    {
        if (!is_numeric($seconds) || $seconds <= 0) {
            return null;
        }

        $minutes = (int) round($seconds / 60);
        if ($minutes < 1) {
            return 'Under 1 min';
        }

        $hours   = intdiv($minutes, 60);
        $minutes = $minutes % 60;

        return trim(($hours ? "{$hours} h " : '') . ($minutes || !$hours ? "{$minutes} min" : ''));
    }

    /**
     * A related model or collection, only if it is already loaded. Walks a dotted path.
     */
    private static function loaded(?Model $model, string $path): mixed
    {
        $current = $model;

        foreach (explode('.', $path) as $relation) {
            if (!$current instanceof Model || !$current->relationLoaded($relation)) {
                return null;
            }

            $current = $current->getRelation($relation);
        }

        return $current;
    }

    private static function date(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (!$value instanceof \DateTimeInterface) {
            return null;
        }

        return CarbonImmutable::instance($value)->setTimezone($timezone);
    }

    private static function text(mixed $value): ?string
    {
        if (!is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private static function headline(mixed $value): ?string
    {
        $value = self::text($value);

        return $value === null ? null : Str::headline($value);
    }

    /**
     * Numbers stay numbers so spreadsheet cells can be summed; anything else is kept as text.
     */
    private static function number(mixed $value): int|float|string|null
    {
        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $text = self::text($value);
        if ($text === null || !is_numeric($text)) {
            return $text;
        }

        return str_contains($text, '.') || stripos($text, 'e') !== false ? (float) $text : (int) $text;
    }

    private static function joined(array $parts): ?string
    {
        $parts = array_values(array_unique(array_filter(array_map(fn ($part) => self::text($part), $parts), fn ($part) => $part !== null)));

        return $parts ? implode(', ', $parts) : null;
    }

    /**
     * Tracking numbers keep their QR code as base64 PNG. Anything else is dropped rather than put in the PDF.
     */
    private static function base64Image(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $value = preg_replace('/\s+/', '', $value);

        return $value !== '' && preg_match('/^[A-Za-z0-9+\/]+={0,2}$/', $value) ? $value : null;
    }
}
