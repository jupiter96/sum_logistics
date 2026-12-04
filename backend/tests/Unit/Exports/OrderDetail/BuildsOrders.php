<?php

namespace Tests\Unit\Exports\OrderDetail;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use sum_logistics\FleetOps\Models\Contact;
use sum_logistics\FleetOps\Models\Driver;
use sum_logistics\FleetOps\Models\Entity;
use sum_logistics\FleetOps\Models\Order;
use sum_logistics\FleetOps\Models\OrderConfig;
use sum_logistics\FleetOps\Models\Payload;
use sum_logistics\FleetOps\Models\Place;
use sum_logistics\FleetOps\Models\PurchaseRate;
use sum_logistics\FleetOps\Models\ServiceQuote;
use sum_logistics\FleetOps\Models\ServiceQuoteItem;
use sum_logistics\FleetOps\Models\ServiceRate;
use sum_logistics\FleetOps\Models\TrackingNumber;
use sum_logistics\FleetOps\Models\TrackingStatus;
use sum_logistics\FleetOps\Models\Vehicle;
use sum_logistics\FleetOps\Models\Waypoint;
use sum_logistics\Models\Company;
use sum_logistics\Models\CustomField;
use sum_logistics\Models\CustomFieldValue;
use sum_logistics\Models\User;

/**
 * Orders built in memory with their relations set by hand, the way OrderDetailLoader would
 * load them, so the export can be tested without a database.
 */
trait BuildsOrders
{
    /**
     * A 1x1 PNG, the shape tracking numbers keep their QR code in.
     */
    protected const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    /**
     * @template T of Model
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected function model(string $class, array $attributes = [], array $relations = []): Model
    {
        $model = new $class();
        // Raw, so no mutator or cast runs on the way in; dates are given as Carbon instances.
        $model->setRawAttributes($attributes);
        foreach ($relations as $name => $value) {
            $model->setRelation($name, is_array($value) ? new Collection($value) : $value);
        }

        return $model;
    }

    protected function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    /**
     * An order with every section filled. Riyadh is UTC+3 all year, so times are easy to check.
     */
    protected function sampleOrder(array $attributes = [], array $relations = []): Order
    {
        $waypointTracking = fn (string $number, string $status) => $this->model(TrackingNumber::class, ['tracking_number' => $number], [
            'status' => $this->model(TrackingStatus::class, ['status' => $status]),
        ]);

        $payload = $this->model(Payload::class, [], [
            'pickup'          => $this->model(Place::class, ['name' => 'Warehouse A', 'street1' => '1 Dock Road', 'city' => 'Riyadh', 'phone' => '+966500000001']),
            'dropoff'         => $this->model(Place::class, ['name' => 'Shop B', 'street1' => '9 King Fahd Road', 'street2' => 'Unit 4', 'city' => 'Riyadh', 'postal_code' => '12211']),
            'return'          => null,
            'waypointMarkers' => [
                // Out of route order on purpose.
                $this->model(Waypoint::class, ['order' => 2], [
                    'place'          => $this->model(Place::class, ['name' => 'Second stop', 'street1' => '2 Road']),
                    'trackingNumber' => $waypointTracking('WP-2', 'Pending'),
                ]),
                $this->model(Waypoint::class, ['order' => 1], [
                    'place'          => $this->model(Place::class, ['name' => 'First stop', 'street1' => '1 Road']),
                    'trackingNumber' => $waypointTracking('WP-1', 'Completed'),
                ]),
            ],
            'entities' => [
                $this->model(Entity::class, [
                    'name'            => 'Box',
                    'type'            => 'parcel',
                    'sku'             => '00123',
                    'description'     => 'Glassware',
                    'weight'          => '2.5',
                    'weight_unit'     => 'kg',
                    'length'          => '30',
                    'width'           => '20',
                    'height'          => '0',
                    'dimensions_unit' => 'cm',
                    'declared_value'  => 1999,
                    'price'           => 4550,
                    'currency'        => 'USD',
                ], [
                    'destination' => $this->model(Place::class, ['name' => 'Shop B']),
                ]),
            ],
        ]);

        $quote = $this->model(ServiceQuote::class, ['amount' => 12000, 'currency' => 'USD'], [
            'serviceRate' => $this->model(ServiceRate::class, ['service_name' => 'Same day']),
            'items'       => [
                // No currency of its own: the quote's applies.
                $this->model(ServiceQuoteItem::class, ['details' => 'Base fee', 'code' => 'BASE', 'amount' => 10000, 'currency' => null]),
                $this->model(ServiceQuoteItem::class, ['details' => 'Fuel', 'code' => 'FUEL', 'amount' => 2000, 'currency' => 'USD']),
            ],
        ]);

        return $this->model(Order::class, array_merge([
            'public_id'     => 'order_test123',
            'internal_id'   => 'INT-7',
            'status'        => 'driver_enroute',
            'type'          => 'transport',
            'pod_required'  => true,
            'pod_method'    => 'signature',
            'distance'      => 12345,
            'time'          => 3900,
            'notes'         => "Ring twice\n<b>fragile</b>",
            'created_at'    => $this->at('2026-12-01 08:00:00'),
            'scheduled_at'  => $this->at('2026-12-02 06:30:00'),
            'dispatched_at' => null,
            'started_at'    => null,
            'updated_at'    => $this->at('2026-12-01 09:15:00'),
        ], $attributes), array_merge([
            'company'        => $this->model(Company::class, ['name' => 'Summit Freight']),
            'orderConfig'    => $this->model(OrderConfig::class, ['name' => 'Transport']),
            'createdBy'      => $this->model(User::class, ['name' => 'Olive Ops']),
            'trackingNumber' => $this->model(TrackingNumber::class, ['tracking_number' => 'TRK0001', 'qr_code' => self::PNG]),
            'trackingStatuses' => [
                $this->model(TrackingStatus::class, ['status' => 'Driver en route', 'details' => 'Driver is on the way', 'code' => 'DRIVER_ENROUTE', 'city' => 'Riyadh', 'country' => 'SA', 'created_at' => $this->at('2026-12-01 10:00:00')]),
                $this->model(TrackingStatus::class, ['status' => 'Order created', 'details' => 'New order', 'code' => 'CREATED', 'created_at' => $this->at('2026-12-01 08:00:00')]),
            ],
            'customer'        => $this->model(Contact::class, ['public_id' => 'contact_1', 'name' => '=HYPERLINK("http://example.com","click")', 'phone' => '+966500000002', 'email' => 'buyer@example.com']),
            'facilitator'     => null,
            'driverAssigned'  => $this->model(Driver::class, ['public_id' => 'driver_1'], [
                'user' => $this->model(User::class, ['name' => 'Dana Driver', 'phone' => '+966500000003', 'email' => 'dana@example.com']),
            ]),
            'vehicleAssigned' => $this->model(Vehicle::class, ['name' => 'Truck 7', 'plate_number' => 'ABC-123']),
            'payload'         => $payload,
            'purchaseRate'    => $this->model(PurchaseRate::class, [], ['serviceQuote' => $quote]),
            'transaction'     => null,
            'customFieldValues' => [
                $this->model(CustomFieldValue::class, ['value' => '["Red","Blue"]'], ['customField' => $this->model(CustomField::class, ['label' => 'Colours', 'order' => 2])]),
                $this->model(CustomFieldValue::class, ['value' => '4471'], ['customField' => $this->model(CustomField::class, ['label' => 'Gate code', 'order' => 1])]),
            ],
        ], $relations));
    }
}
