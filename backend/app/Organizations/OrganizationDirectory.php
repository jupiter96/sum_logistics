<?php

namespace App\Organizations;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\User;

/**
 * Finds organizations and people across the whole platform, for system admins.
 *
 * Organizations that are not archived are listed by core-api (GET int/v1/companies?view=admin).
 */
class OrganizationDirectory
{
    public const PEOPLE_LIMIT = 20;

    public function find(string $id, bool $withArchived = false): Company
    {
        $query   = $withArchived ? Company::withTrashed() : Company::query();
        $company = $query->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first();

        if (!$company) {
            throw new OrganizationException('Organization not found.', 404);
        }

        return $company;
    }

    /**
     * A page of archived organizations, the latest first.
     */
    public function archived(?string $search, int $page, int $perPage): LengthAwarePaginator
    {
        $companies = Company::onlyTrashed()
            ->with('owner')
            ->when($search, fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('public_id', $search)
                ->orWhereHas('owner', fn ($owner) => $owner->where('name', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))))
            ->orderByDesc('deleted_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $members = $this->memberCounts($companies->pluck('uuid'));

        return $companies->through(fn (Company $company) => $this->archivedRow($company, $members[$company->uuid] ?? 0));
    }

    /**
     * What is known of an archived organization without opening it.
     */
    public function archivedRow(Company $company, ?int $members = null): array
    {
        return [
            'id'              => $company->uuid,
            'uuid'            => $company->uuid,
            'public_id'       => $company->public_id,
            'name'            => $company->name,
            'status'          => $company->status ?: 'active',
            'country'         => $company->country,
            'owner'           => $company->owner ? ['name' => $company->owner->name, 'email' => $company->owner->email] : null,
            'members_count'   => $members ?? ($this->memberCounts(collect([$company->uuid]))[$company->uuid] ?? 0),
            'archived_at'     => $company->deleted_at,
            'archived_by'     => data_get($company->meta, OrganizationLifecycle::ARCHIVE_META . '.by_name'),
            'archived_reason' => data_get($company->meta, OrganizationLifecycle::ARCHIVE_META . '.reason'),
            'created_at'      => $company->created_at,
        ];
    }

    /**
     * People who can own or join an organization, by name, email or phone. Accounts that belong
     * to a driver, customer or contact profile are left out: they are managed there.
     *
     * @return Collection<int, array>
     */
    public function people(?string $search, ?Company $company = null): Collection
    {
        $users = User::query()
            ->notManaged()
            ->when($search, fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', "%{$search}%")
                ->orWhere('email', 'like', "%{$search}%")
                ->orWhere('phone', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit(self::PEOPLE_LIMIT)
            ->get(['id', 'uuid', 'public_id', 'name', 'email', 'phone', 'type', 'status']);

        $memberships = CompanyUser::whereIn('user_uuid', $users->pluck('uuid'))
            ->whereIn('company_uuid', Company::query()->select('uuid'))
            ->get(['user_uuid', 'company_uuid'])
            ->groupBy('user_uuid');

        return $users->map(fn (User $user) => [
            'uuid'          => $user->uuid,
            'public_id'     => $user->public_id,
            'name'          => $user->name,
            'email'         => $user->email,
            'phone'         => $user->phone,
            'status'        => $user->status,
            'is_admin'      => $user->isAdmin(),
            'organizations' => $memberships->get($user->uuid, collect())->count(),
            'is_member'     => $company !== null && $memberships->get($user->uuid, collect())->contains('company_uuid', $company->uuid),
        ])->values();
    }

    /**
     * @return array<string, int> organization uuid => members
     */
    private function memberCounts(Collection $companies): array
    {
        return DB::connection((new CompanyUser())->getConnectionName())
            ->table('company_users')
            ->join('users', 'users.uuid', '=', 'company_users.user_uuid')
            ->whereNull('company_users.deleted_at')
            ->whereNull('users.deleted_at')
            ->whereIn('company_users.company_uuid', $companies)
            ->groupBy('company_users.company_uuid')
            ->selectRaw('company_users.company_uuid AS company, COUNT(DISTINCT company_users.user_uuid) AS members')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->company => (int) $row->members])
            ->all();
    }
}
