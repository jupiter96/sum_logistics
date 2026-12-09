<?php

namespace App\Organizations;

use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use sum_logistics\Events\UserCreatedNewCompany;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\User;

/**
 * What happens to an organization as a whole: created, edited, suspended, archived, restored.
 *
 * Archiving is a soft delete. Nothing the organization owns is touched, so restoring brings
 * everything back; until then EnsureOrganizationIsOpen keeps its members and API keys out.
 */
class OrganizationLifecycle
{
    public const STATUSES = ['active', 'inactive', 'suspended'];

    /** The details an admin can edit. */
    public const FIELDS = ['name', 'description', 'phone', 'website_url', 'type', 'currency', 'country', 'timezone', 'plan', 'trial_ends_at'];

    /** Where the organization's meta says who archived it and why. */
    public const ARCHIVE_META = 'archive';

    public const BULK_ACTIONS = ['activate', 'deactivate', 'suspend', 'archive', 'restore'];

    public function __construct(
        private OrganizationActivity $activity,
        private OrganizationDirectory $directory,
        private OrganizationMembers $members,
        private OrganizationInvitations $invitations,
    ) {
    }

    /**
     * @param array  $fields FIELDS, and optionally `status` and `onboarding_completed`
     * @param ?array $owner  the owner as OrganizationMembers::person() takes it, or null for none yet
     *
     * @return array{company: Company, owner: ?User, invited: bool, invitation_sent: bool}
     */
    public function create(array $fields, ?array $owner, User $actor): array
    {
        $ownerUser = $owner ? $this->members->person($owner) : null;
        $isNew     = $owner && !$ownerUser;

        [$company, $ownerUser, $invitation] = $this->transaction(function () use ($fields, $owner, $ownerUser, $isNew, $actor) {
            $company = Company::create(array_merge(Arr::only($fields, self::FIELDS), [
                'status'                       => $this->storedStatus($fields['status'] ?? 'active'),
                'onboarding_completed_at'      => ($fields['onboarding_completed'] ?? true) ? now() : null,
                'onboarding_completed_by_uuid' => ($fields['onboarding_completed'] ?? true) ? $actor->uuid : null,
            ]));

            if ($owner) {
                $ownerUser = $ownerUser ?? $this->members->createUser($company, $owner);
                $this->members->join($company, $ownerUser, null, true);
            }

            return [$company, $ownerUser, $isNew ? $this->invitations->create($company, $ownerUser, null, $actor) : null];
        });

        $this->activity->record($actor, $company, 'Organization created', [
            'attributes' => Arr::only($company->getAttributes(), ['name', 'status', 'country', 'currency', 'timezone', 'plan', 'owner_uuid']),
        ], 'created');

        if ($ownerUser) {
            event(new UserCreatedNewCompany($ownerUser, $company));
        }

        return [
            'company'         => $company->refresh(),
            'owner'           => $ownerUser,
            'invited'         => $invitation !== null,
            'invitation_sent' => $invitation !== null && $this->invitations->deliver($invitation, $ownerUser),
        ];
    }

    public function update(Company $company, array $fields, User $actor): Company
    {
        $company->fill(Arr::only($fields, self::FIELDS));
        $changed = array_keys($company->getDirty());

        if ($changed) {
            $old = Arr::only($company->getOriginal(), $changed);
            $company->save();
            $this->activity->record($actor, $company, 'Organization details updated', ['old' => $old, 'attributes' => Arr::only($company->getAttributes(), $changed)]);
        }

        return $company;
    }

    public function setStatus(Company $company, string $status, User $actor): void
    {
        $previous = $company->status ?: 'active';
        if ($previous === $status) {
            return;
        }

        // core-api keeps "active" as null; its filters and its own status endpoint expect that.
        $company->status = $this->storedStatus($status);
        $company->save();

        $this->activity->record($actor, $company, 'Organization status changed', ['old' => ['status' => $previous], 'attributes' => ['status' => $status]]);
    }

    public function archive(Company $company, ?string $reason, User $actor): void
    {
        if ($company->uuid === session('company')) {
            throw new OrganizationException('You are signed in to this organization. Switch to another one before archiving it.');
        }

        $signedIn = User::where('company_uuid', $company->uuid)->get();
        $next     = $this->otherOrganizations($signedIn, $company);

        $stranded = $signedIn->first(fn (User $user) => $user->isAdmin() && !$next->has($user->uuid));
        if ($stranded) {
            throw new OrganizationException("{$stranded->name} is a system admin who belongs to no other organization. Add them to one before archiving this one.");
        }

        $this->transaction(function () use ($company, $reason, $actor, $signedIn, $next) {
            // Members who also belong elsewhere carry on there; the others are told it is archived.
            foreach ($signedIn as $user) {
                if ($next->has($user->uuid)) {
                    $user->company_uuid = $next->get($user->uuid);
                    $user->save();
                }
            }

            $company->setMeta(self::ARCHIVE_META, ['by_uuid' => $actor->uuid, 'by_name' => $actor->name, 'reason' => $reason]);
            $company->save();
            $company->delete();
        });

        $signedIn->each(fn (User $user) => $this->members->forget($user));

        $this->activity->record($actor, $company, 'Organization archived', ['attributes' => array_filter(['reason' => $reason])], 'deleted');
    }

    public function restore(Company $company, User $actor): void
    {
        if (!$company->trashed()) {
            return;
        }

        $company->meta = Arr::except((array) $company->meta, self::ARCHIVE_META) ?: null;
        $company->restore();

        $this->activity->record($actor, $company, 'Organization restored', [], 'restored');
    }

    /**
     * One action on several organizations. One that cannot be done does not stop the rest.
     *
     * @param list<string> $ids
     *
     * @return array{done: int, failed: list<array{id: string, name: ?string, error: string}>}
     */
    public function bulk(string $action, array $ids, ?string $reason, User $actor): array
    {
        $done   = 0;
        $failed = [];

        foreach (array_unique($ids) as $id) {
            $company = null;
            try {
                $company = $this->directory->find($id, $action === 'restore');
                match ($action) {
                    'activate'   => $this->setStatus($company, 'active', $actor),
                    'deactivate' => $this->setStatus($company, 'inactive', $actor),
                    'suspend'    => $this->setStatus($company, 'suspended', $actor),
                    'archive'    => $this->archive($company, $reason, $actor),
                    'restore'    => $this->restore($company, $actor),
                };
                $done++;
            } catch (OrganizationException $e) {
                $failed[] = ['id' => $id, 'name' => $company?->name, 'error' => $e->getMessage()];
            }
        }

        return ['done' => $done, 'failed' => $failed];
    }

    /**
     * Another organization that each of these people belongs to, where there is one.
     *
     * @return Collection<string, string> user uuid => organization uuid
     */
    private function otherOrganizations(Collection $users, Company $except): Collection
    {
        return CompanyUser::whereIn('user_uuid', $users->pluck('uuid'))
            ->where('company_uuid', '!=', $except->uuid)
            ->whereIn('company_uuid', Company::query()->select('uuid'))
            ->orderByDesc('id')
            ->pluck('company_uuid', 'user_uuid');
    }

    private function storedStatus(string $status): ?string
    {
        return $status === 'active' ? null : $status;
    }

    private function transaction(\Closure $work): mixed
    {
        return DB::connection((new Company())->getConnectionName())->transaction($work);
    }
}
