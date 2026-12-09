<?php

namespace App\Http\Controllers\Admin;

use App\Organizations\OrganizationDirectory;
use App\Organizations\OrganizationInvitations;
use App\Organizations\OrganizationMembers;
use Illuminate\Http\JsonResponse;
use sum_logistics\Http\Requests\AdminRequest;

/**
 * The members of an organization, their roles and the invitations to join it, for system admins.
 *
 *     GET    int/v1/admin/organizations/{id}/members                       ?query=, ?status=, ?role=, ?sort=, ?page=, ?limit=
 *     POST   int/v1/admin/organizations/{id}/members                       add or invite someone
 *     PATCH  int/v1/admin/organizations/{id}/members/{user}                change a member's role
 *     GET    int/v1/admin/organizations/{id}/roles                         the roles a member can have
 *     GET    int/v1/admin/organizations/{id}/invitations
 *     POST   int/v1/admin/organizations/{id}/invitations/{invite}/resend
 *     DELETE int/v1/admin/organizations/{id}/invitations/{invite}          revoke
 *
 * Routes: App\Providers\RouteServiceProvider::mapOrganizationAdminRoutes().
 */
class OrganizationMemberController extends AdminController
{
    public function __construct(private OrganizationDirectory $directory, private OrganizationMembers $members, private OrganizationInvitations $invitations)
    {
    }

    public function index(AdminRequest $request, string $id): JsonResponse
    {
        $page = $this->members->page(
            $this->directory->find($id),
            array_filter($request->query(), 'is_string'),
            $this->pageNumber($request),
            $this->pageSize($request),
        );

        return response()->json(['users' => $page->items(), 'meta' => $this->meta($page)]);
    }

    public function store(AdminRequest $request, string $id): JsonResponse
    {
        $company = $this->directory->find($id);
        $fields  = $this->validated($request, [
            'user'   => ['nullable', 'string', 'required_without:email'],
            'email'  => ['nullable', 'email', 'max:191', 'required_without:user'],
            'name'   => ['nullable', 'string', 'max:191'],
            'phone'  => ['nullable', 'string', 'max:50'],
            'role'   => ['required', 'string'],
            'invite' => ['sometimes', 'boolean'],
            'owner'  => ['sometimes', 'boolean'],
        ], ['role.required' => 'Select a role for this person.', 'user.required_without' => 'Choose a person or enter an email address.']);

        $added = $this->members->add(
            $company,
            $fields,
            $this->members->role($company, $fields['role']),
            $request->boolean('invite'),
            $request->boolean('owner'),
            $request->user(),
        );

        return response()->json(['user' => ['uuid' => $added['user']->uuid, 'name' => $added['user']->name, 'email' => $added['user']->email]] + $added, 201);
    }

    public function updateRole(AdminRequest $request, string $id, string $user): JsonResponse
    {
        $company = $this->directory->find($id);
        $fields  = $this->validated($request, ['role' => ['required', 'string']], ['role.required' => 'Select a role.']);

        return response()->json(['user' => $this->members->changeRole($company, $user, $this->members->role($company, $fields['role']), $request->user())]);
    }

    public function roles(AdminRequest $request, string $id): JsonResponse
    {
        return response()->json(['roles' => $this->members->roles($this->directory->find($id))]);
    }

    public function invitations(AdminRequest $request, string $id): JsonResponse
    {
        return response()->json(['invitations' => $this->invitations->all($this->directory->find($id))]);
    }

    public function resendInvitation(AdminRequest $request, string $id, string $invite): JsonResponse
    {
        return response()->json(['sent' => $this->invitations->resend($this->directory->find($id), $invite, $request->user())]);
    }

    public function revokeInvitation(AdminRequest $request, string $id, string $invite): JsonResponse
    {
        $this->invitations->revoke($this->directory->find($id), $invite, $request->user());

        return response()->json(['status' => 'ok']);
    }
}
