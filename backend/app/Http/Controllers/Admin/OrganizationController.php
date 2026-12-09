<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ResolvesReaderTimezone;
use App\Organizations\OrganizationDirectory;
use App\Organizations\OrganizationLifecycle;
use App\Organizations\OrganizationSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use sum_logistics\Http\Requests\AdminRequest;
use sum_logistics\Http\Resources\Organization;
use sum_logistics\Support\OrganizationAdminSummary;

/**
 * Managing the platform's organizations, for system admins (AdminRequest turns others away).
 *
 *     GET    int/v1/admin/organizations/summary       figures for the overview
 *     GET    int/v1/admin/organizations/archived      archived organizations (?query=, ?page=, ?limit=)
 *     GET    int/v1/admin/organizations/people        who can own or join one (?query=, ?organization=)
 *     POST   int/v1/admin/organizations               create, with or without an owner
 *     POST   int/v1/admin/organizations/bulk          one action on several
 *     GET    int/v1/admin/organizations/{id}          one organization, archived or not
 *     PATCH  int/v1/admin/organizations/{id}          edit its details
 *     DELETE int/v1/admin/organizations/{id}          archive it
 *     POST   int/v1/admin/organizations/{id}/restore  bring it back
 *
 * {id} is a uuid or public id. core-api has the rest (int/v1/companies): the list, status,
 * onboarding, usage, ownership and activating or removing members. Editing is here because
 * core-api's own PUT companies/{id} only finds the organization the admin is signed in to.
 *
 * Routes: App\Providers\RouteServiceProvider::mapOrganizationAdminRoutes().
 */
class OrganizationController extends AdminController
{
    use ResolvesReaderTimezone;

    /** What the fields are called in messages. */
    private const NAMES = [
        'website_url'   => 'website',
        'trial_ends_at' => 'trial end date',
        'owner.name'    => 'owner name',
        'owner.email'   => 'owner email',
        'owner.phone'   => 'owner phone',
    ];

    public function __construct(private OrganizationDirectory $directory, private OrganizationLifecycle $lifecycle)
    {
    }

    public function summary(AdminRequest $request, OrganizationSummary $summary): JsonResponse
    {
        return response()->json($summary->build($this->timezone($request)));
    }

    public function archived(AdminRequest $request): JsonResponse
    {
        $page = $this->directory->archived($this->search($request), $this->pageNumber($request), $this->pageSize($request));

        return response()->json(['organizations' => $page->items(), 'meta' => $this->meta($page)]);
    }

    public function people(AdminRequest $request): JsonResponse
    {
        $company = $request->query('organization') ? $this->directory->find((string) $request->query('organization')) : null;

        return response()->json(['people' => $this->directory->people($this->search($request), $company)]);
    }

    public function show(AdminRequest $request, string $id): JsonResponse
    {
        $company = $this->directory->find($id, true);

        return response()->json([
            'organization' => new Organization($company),
            'archive'      => $company->trashed() ? $this->directory->archivedRow($company) : null,
            'usage'        => OrganizationAdminSummary::usage($company),
        ]);
    }

    public function store(AdminRequest $request): JsonResponse
    {
        $fields = $this->fields($request, 'required', [
            'status'               => ['sometimes', Rule::in(OrganizationLifecycle::STATUSES)],
            'onboarding_completed' => ['sometimes', 'boolean'],
            'owner'                => ['nullable', 'array'],
            'owner.user'           => ['nullable', 'string'],
            'owner.name'           => ['nullable', 'string', 'max:191', 'required_with:owner.email'],
            'owner.email'          => ['nullable', 'email', 'max:191'],
            'owner.phone'          => ['nullable', 'string', 'max:50'],
        ]);

        $created = $this->lifecycle->create($fields, ($fields['owner'] ?? null) ?: null, $request->user());

        return response()->json([
            'company'         => new Organization($created['company']),
            'invited'         => $created['invited'],
            'invitation_sent' => $created['invitation_sent'],
        ], 201);
    }

    public function update(AdminRequest $request, string $id): JsonResponse
    {
        $company = $this->directory->find($id);
        $fields  = $this->fields($request, 'filled');

        return response()->json(['company' => new Organization($this->lifecycle->update($company, $fields, $request->user())->refresh())]);
    }

    public function destroy(AdminRequest $request, string $id): JsonResponse
    {
        $fields = $this->validated($request, ['reason' => ['nullable', 'string', 'max:500']]);
        $this->lifecycle->archive($this->directory->find($id), $fields['reason'] ?? null, $request->user());

        return response()->json(['status' => 'ok']);
    }

    public function restore(AdminRequest $request, string $id): JsonResponse
    {
        $company = $this->directory->find($id, true);
        $this->lifecycle->restore($company, $request->user());

        return response()->json(['company' => new Organization($company->refresh())]);
    }

    public function bulk(AdminRequest $request): JsonResponse
    {
        $fields = $this->validated($request, [
            'action'          => ['required', Rule::in(OrganizationLifecycle::BULK_ACTIONS)],
            'organizations'   => ['required', 'array', 'min:1', 'max:100'],
            'organizations.*' => ['string'],
            'reason'          => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json($this->lifecycle->bulk($fields['action'], $fields['organizations'], $fields['reason'] ?? null, $request->user()));
    }

    /**
     * An organization's details from the request, as they are stored.
     *
     * @param string $name whether a name is 'required', or only may not be emptied ('filled')
     */
    private function fields(AdminRequest $request, string $name, array $rules = []): array
    {
        $fields = $this->validated($request, $rules + [
            'name'          => [$name, 'string', 'max:191'],
            'description'   => ['nullable', 'string', 'max:255'],
            'phone'         => ['nullable', 'string', 'max:50'],
            'website_url'   => ['nullable', 'url', 'max:255'],
            'type'          => ['nullable', 'string', 'max:100'],
            'currency'      => ['nullable', 'string', 'size:3'],
            'country'       => ['nullable', 'string', 'size:2'],
            'timezone'      => ['nullable', 'timezone'],
            'plan'          => ['nullable', 'string', 'max:100'],
            'trial_ends_at' => ['nullable', 'date_format:Y-m-d'],
        ], [], self::NAMES);

        foreach (['currency', 'country'] as $code) {
            if (!empty($fields[$code])) {
                $fields[$code] = strtoupper($fields[$code]);
            }
        }

        // The last day of a trial is part of it.
        if (!empty($fields['trial_ends_at'])) {
            $fields['trial_ends_at'] = Carbon::parse($fields['trial_ends_at'])->endOfDay();
        }

        return $fields;
    }
}
