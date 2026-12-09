<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Keep members out of closed organizations
    |--------------------------------------------------------------------------
    |
    | When on, members and API keys of an organization that is archived, or whose
    | status is listed below, get a 403 instead of data (see
    | App\Http\Middleware\EnsureOrganizationIsOpen). System admins are never kept
    | out of the console, so they can always undo it.
    |
    */

    'enforce_access' => env('ORGANIZATION_ACCESS_ENFORCED', true),

    'closed_statuses' => ['suspended'],

    /*
    |--------------------------------------------------------------------------
    | Invitations sent by a system admin
    |--------------------------------------------------------------------------
    |
    | How long an invitation to join an organization can be accepted, in hours.
    | Sending it again starts over.
    |
    */

    'invitation_hours' => (int) env('ORGANIZATION_INVITATION_HOURS', 168),
];
