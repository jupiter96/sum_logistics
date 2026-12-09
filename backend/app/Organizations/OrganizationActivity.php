<?php

namespace App\Organizations;

use Illuminate\Database\Eloquent\Model;
use sum_logistics\Models\Company;
use sum_logistics\Models\User;

/**
 * Records what an admin did to an organization, the way core-api's own admin actions are
 * recorded, so that it shows on the organization's Activity tab.
 */
class OrganizationActivity
{
    /**
     * @param string $event 'created', 'updated', 'deleted' or 'restored'
     */
    public function record(User $actor, Company $company, string $description, array $properties = [], string $event = 'updated', ?Model $subject = null): void
    {
        $activity = activity('admin')
            ->causedBy($actor)
            ->performedOn($subject ?? $company)
            ->withProperties($properties)
            ->event($event)
            ->log($description);

        // The Activity tab reads by organization. Null when activity logging is turned off.
        if ($activity) {
            $activity->company_id = $company->uuid;
            $activity->save();
        }
    }
}
