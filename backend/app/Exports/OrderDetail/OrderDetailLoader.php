<?php

namespace App\Exports\OrderDetail;

use sum_logistics\FleetOps\Models\Order;

/**
 * Finds the order to export, with everything OrderDetailReport reads.
 */
class OrderDetailLoader
{
    /**
     * Every relation OrderDetailReport reads. The report never loads anything itself, so a
     * relation missing here shows up as an empty field in the files, not as extra queries.
     */
    public const RELATIONS = [
        'company',
        'orderConfig',
        'createdBy',
        'trackingNumber',
        'trackingStatuses',
        'customer',
        'facilitator',
        'driverAssigned.user',
        'vehicleAssigned',
        'payload.pickup',
        'payload.dropoff',
        'payload.return',
        'payload.waypointMarkers.place',
        'payload.waypointMarkers.trackingNumber.status',
        'payload.entities.destination',
        'purchaseRate.serviceQuote.items',
        'purchaseRate.serviceQuote.serviceRate',
        'transaction',
        'customFieldValues.customField',
    ];

    /**
     * The order with this public id or uuid, if it belongs to the company. Deleted orders are not found.
     */
    public function find(string $id, ?string $companyUuid): ?Order
    {
        if (!$companyUuid) {
            return null;
        }

        // The id match is grouped so the company constraint applies to both arms.
        return Order::where(function ($query) use ($id) {
            $query->where('public_id', $id)->orWhere('uuid', $id);
        })
            ->where('company_uuid', $companyUuid)
            ->with(self::RELATIONS)
            ->first();
    }
}
