<?php

namespace App\Http\Controllers;

use App\Http\Middleware\EnsureOrganizationIsOpen;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Tells a console user whether their organization is open to them (GET int/v1/auth/organization-access),
 * so that the console can say what happened when it is not. See EnsureOrganizationIsOpen.
 */
class OrganizationAccessController extends Controller
{
    public function show(Request $request, EnsureOrganizationIsOpen $guard): JsonResponse
    {
        $refusal = $guard->refusal($request);

        return response()->json(['open' => $refusal === null, 'message' => $refusal]);
    }
}
