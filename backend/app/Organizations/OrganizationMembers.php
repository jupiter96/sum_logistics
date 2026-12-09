<?php

namespace App\Organizations;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use sum_logistics\Http\Controllers\Internal\v1\AuthController;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\Role;
use sum_logistics\Models\User;
use sum_logistics\Services\UserCacheService;
use sum_logistics\Support\OrganizationAdminSummary;

/**
 * The people in an organization and the role each has there, for system admins.
 *
 * core-api's own member list for admins (GET int/v1/companies/{id}/users) shows the role a
 * person has in the organization they are signed in to, and the status of their account. Both
 * differ from organization to organization, so this reads the membership instead.
 */
class OrganizationMembers
{
    public const SORTS = [
        'name'       => 'users.name',
        'email'      => 'users.email',
        'status'     => 'company_users.status',
        'created_at' => 'company_users.created_at',
        'joined_at'  => 'company_users.created_at',
    ];

    public function __construct(private OrganizationActivity $activity, private OrganizationInvitations $invitations)
    {
    }

    /**
     * @param array{query?: ?string, status?: ?string, role?: ?string, sort?: ?string} $filters
     */
    public function page(Company $company, array $filters, int $page, int $perPage): LengthAwarePaginator
    {
        $search     = trim((string) ($filters['query'] ?? ''));
        $sort       = (string) ($filters['sort'] ?? '-created_at');
        $column     = self::SORTS[ltrim($sort, '-')] ?? self::SORTS['created_at'];
        $membership = CompanyUser::query()
            ->join('users', 'users.uuid', '=', 'company_users.user_uuid')
            ->whereNull('users.deleted_at')
            ->where('company_users.company_uuid', $company->uuid)
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('users.name', 'like', "%{$search}%")
                ->orWhere('users.email', 'like', "%{$search}%")
                ->orWhere('users.phone', 'like', "%{$search}%")))
            ->when($filters['status'] ?? null, fn ($query, $status) => $status === 'active'
                ? $query->where(fn ($query) => $query->whereNull('company_users.status')->orWhere('company_users.status', 'active'))
                : $query->where('company_users.status', $status))
            ->when($filters['role'] ?? null, fn ($query, $role) => $query->whereHas('roles', fn ($roles) => $roles->where('roles.id', $role)))
            ->orderBy($column, str_starts_with($sort, '-') ? 'desc' : 'asc')
            ->orderBy('company_users.id')
            ->select('company_users.*')
            ->with(['user.avatar', 'roles' => fn ($roles) => $roles->without('permissions')])
            ->paginate($perPage, ['company_users.*'], 'page', $page);

        OrganizationAdminSummary::attachAuthentication($membership->getCollection()->pluck('user')->filter()->values());

        return $membership->through(fn (CompanyUser $member) => $this->row($company, $member));
    }

    /**
     * The roles a member of the organization can have: its own and the platform's.
     *
     * @return Collection<int, array>
     */
    public function roles(Company $company): Collection
    {
        return $this->roleQuery($company)
            ->orderByRaw('CASE WHEN company_uuid IS NULL THEN 1 ELSE 0 END')
            ->orderBy('name')
            ->get()
            ->map(fn (Role $role) => [
                'id'          => $role->id,
                'name'        => $role->name,
                'description' => $role->description,
                'custom'      => $role->company_uuid !== null,
            ]);
    }

    public function role(Company $company, string $id): Role
    {
        $role = $this->roleQuery($company)->where('id', $id)->first();

        if (!$role) {
            throw new OrganizationException('The selected role is not available in this organization.');
        }

        return $role;
    }

    /**
     * Adds someone to the organization. An account that exists either joins at once or is sent an
     * invitation to accept; a new email address always gets an account and an invitation, since
     * the person has yet to choose a password.
     *
     * @param array{user?: ?string, name?: ?string, email?: ?string, phone?: ?string} $person
     *
     * @return array{user: User, joined: bool, invited: bool, invitation_sent: bool}
     */
    public function add(Company $company, array $person, Role $role, bool $invite, bool $owner, User $actor): array
    {
        $user = $this->person($person);

        if ($user && CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->exists()) {
            throw new OrganizationException("{$this->label($user)} is already a member of this organization.");
        }

        // Nobody can own an organization they have not joined.
        $invite = $invite && !$owner && $user !== null;
        if ($invite && !$user->email) {
            throw new OrganizationException('This account has no email address to invite. Add the person to the organization directly.');
        }
        if ($invite && $this->invitations->isInvited($company, $user->email)) {
            throw new OrganizationException("{$user->email} has already been invited to this organization.");
        }

        [$user, $invitation] = $company->getConnection()->transaction(function () use ($company, $person, $user, $role, $invite, $owner, $actor) {
            $isNew = $user === null;
            $user  = $user ?? $this->createUser($company, $person);

            if (!$invite) {
                $this->join($company, $user, $role, $owner);
            }

            return [$user, $isNew || $invite ? $this->invitations->create($company, $user, $role, $actor) : null];
        });

        $sent = $invitation !== null && $this->invitations->deliver($invitation, $user);

        $this->activity->record($actor, $company, $invite ? 'Organization user invited' : 'Organization user added', [
            'attributes' => array_filter(['user_uuid' => $user->uuid, 'email' => $user->email, 'role' => $role->name, 'owner' => $owner ?: null]),
        ], 'created', $user);

        return ['user' => $user, 'joined' => !$invite, 'invited' => $invitation !== null, 'invitation_sent' => $sent];
    }

    /**
     * Makes someone a member, and the owner if asked; an owner is always an Administrator.
     */
    public function join(Company $company, User $user, ?Role $role, bool $owner): CompanyUser
    {
        $member = $company->addUser($user);

        if ($owner) {
            $company->assignOwner($user);
        } elseif ($role) {
            $member->assignSingleRole($role);
        }

        // Someone with nowhere to sign in to starts here; everyone else stays where they are.
        if (!$user->company_uuid || Company::where('uuid', $user->company_uuid)->doesntExist()) {
            $user->company_uuid = $company->uuid;
            $user->save();
        }

        $this->forget($user);

        return $member;
    }

    public function changeRole(Company $company, string $userId, Role $role, User $actor): array
    {
        [$user, $member] = $this->member($company, $userId);

        if ($user->isManagedAccount()) {
            throw new OrganizationException('Drivers, customers and contacts are managed from their own profile and have no console role.');
        }

        if ($company->owner_uuid === $user->uuid && $role->name !== 'Administrator') {
            throw new OrganizationException('The owner is always an Administrator. Transfer ownership before changing this role.');
        }

        $previous = $member->roles()->without('permissions')->value('name');
        $member->assignSingleRole($role);
        $this->forget($user);

        $this->activity->record($actor, $company, 'Organization user role changed', [
            'old'        => ['role' => $previous],
            'attributes' => ['role' => $role->name, 'user_uuid' => $user->uuid, 'email' => $user->email],
        ], 'updated', $user);

        return $this->row($company, $member->load(['user.avatar', 'roles' => fn ($roles) => $roles->without('permissions')]));
    }

    /**
     * The account the request names, or null when its email address has none yet.
     */
    public function person(array $person): ?User
    {
        $email = strtolower(trim((string) ($person['email'] ?? '')));

        if (!empty($person['user'])) {
            $user = User::where('uuid', $person['user'])->orWhere('public_id', $person['user'])->first();
            if (!$user) {
                throw new OrganizationException('The selected person was not found.', 404);
            }
        } else {
            $user = User::where('email', $email)->first();
            if (!$user && $email === '') {
                throw new OrganizationException('Choose a person or enter an email address.');
            }
            if (!$user && empty($person['name'])) {
                throw new OrganizationException('Enter the name of the new person.');
            }
            // Phone numbers sign people in, so two accounts cannot share one.
            if (!$user && !empty($person['phone']) && User::where('phone', $person['phone'])->exists()) {
                throw new OrganizationException('Another account already uses this phone number.');
            }
        }

        if ($user && $user->isManagedAccount()) {
            throw new OrganizationException("{$this->label($user)} is a {$user->getType()} account, managed from its own profile. Use another email address.");
        }

        return $user;
    }

    /**
     * An account that waits for its person to accept the invitation and choose a password.
     */
    public function createUser(Company $company, array $person): User
    {
        $user = User::create([
            'company_uuid' => $company->uuid,
            'name'         => trim($person['name']),
            'email'        => strtolower(trim($person['email'])),
            'phone'        => ($person['phone'] ?? null) ?: null,
            'username'     => Str::slug($person['name'] . '_' . Str::random(4), '_'),
            'timezone'     => $company->timezone,
            'country'      => $company->country,
            'status'       => 'pending',
        ]);

        return $user->setUserType('user');
    }

    /**
     * Drops what core-api keeps in its cache about a person's organizations and permissions.
     */
    public function forget(User $user): void
    {
        AuthController::clearUserOrganizationsCache($user->uuid);
        UserCacheService::invalidateUser($user);
    }

    /**
     * @return array{0: User, 1: CompanyUser}
     */
    private function member(Company $company, string $userId): array
    {
        $user   = User::where('uuid', $userId)->orWhere('public_id', $userId)->first();
        $member = $user ? CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->first() : null;

        if (!$member) {
            throw new OrganizationException('This person is not a member of the organization.', 404);
        }

        return [$user, $member];
    }

    private function roleQuery(Company $company)
    {
        return Role::query()
            ->without('permissions')
            ->where(fn ($query) => $query->where('company_uuid', $company->uuid)->orWhereNull('company_uuid'));
    }

    /**
     * A member as the console's `user` model, with the membership beside it.
     */
    private function row(Company $company, CompanyUser $member): array
    {
        $user = $member->user;
        $role = $member->roles->first();

        return array_merge([
            'id'                => $user->uuid,
            'uuid'              => $user->uuid,
            'public_id'         => $user->public_id,
            'name'              => $user->name,
            'email'             => $user->email,
            'phone'             => $user->phone,
            'avatar_url'        => $user->avatar_url,
            'type'              => $user->type,
            'status'            => $user->status,
            'is_admin'          => $user->isAdmin(),
            'email_verified_at' => $user->email_verified_at,
            'phone_verified_at' => $user->phone_verified_at,
            'last_login'        => $user->last_login,
            'created_at'        => $user->created_at,
            'updated_at'        => $user->updated_at,
            'membership'        => [
                'status'     => $member->status ?: 'active',
                'role_id'    => $role?->id,
                'role_name'  => $role?->name,
                'is_owner'   => $company->owner_uuid === $user->uuid,
                'is_managed' => $user->isManagedAccount(),
                'joined_at'  => $member->created_at,
            ],
        ], $user->getAttribute('admin_authentication') ?? []);
    }

    private function label(User $user): string
    {
        return $user->name ?: ($user->email ?: 'This person');
    }
}
