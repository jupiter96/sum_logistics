<?php

namespace App\Organizations;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\Invite;
use sum_logistics\Models\Role;
use sum_logistics\Models\User;
use sum_logistics\Notifications\UserInvited;
use sum_logistics\Scopes\ExpiryScope;
use sum_logistics\Support\Utils;

/**
 * Invitations to join an organization: core-api's own invites, accepted on its own page.
 */
class OrganizationInvitations
{
    public const REASON = 'join_company';

    public function __construct(private OrganizationActivity $activity)
    {
    }

    /**
     * Every invitation that was neither accepted nor revoked, the latest first. Expired ones too:
     * an admin may want to send those again.
     *
     * @return Collection<int, array>
     */
    public function all(Company $company): Collection
    {
        $invites = $this->query($company)->latest()->latest('id')->get();
        $emails  = $invites->map(fn (Invite $invite) => $this->email($invite))->filter()->unique();
        $people  = User::whereIn('email', $emails)->get(['id', 'uuid', 'name', 'email', 'status'])->keyBy(fn (User $user) => strtolower($user->email));
        $senders = User::withTrashed()->whereIn('uuid', $invites->pluck('created_by_uuid')->filter())->pluck('name', 'uuid');
        $roles   = Role::withTrashed()->without('permissions')->whereIn('id', $invites->map(fn (Invite $invite) => $invite->getMeta('role_uuid'))->filter())->pluck('name', 'id');
        $members = CompanyUser::where('company_uuid', $company->uuid)->whereIn('user_uuid', $people->pluck('uuid'))->pluck('user_uuid')->flip();

        return $invites->map(function (Invite $invite) use ($people, $senders, $roles, $members) {
            $email = $this->email($invite);
            $user  = $people->get(strtolower((string) $email));

            return [
                'id'         => $invite->uuid,
                'uuid'       => $invite->uuid,
                'email'      => $email,
                'name'       => $user?->name,
                'role'       => $roles->get($invite->getMeta('role_uuid')),
                'status'     => $this->hasExpired($invite) ? 'expired' : 'pending',
                'is_member'  => $user !== null && $members->has($user->uuid),
                'invited_by' => $senders->get($invite->created_by_uuid),
                'created_at' => $invite->created_at,
                'expires_at' => $invite->expires_at ? Carbon::parse($invite->expires_at) : null,
            ];
        });
    }

    /**
     * Whether an invitation the person can still accept is already out.
     */
    public function isInvited(Company $company, string $email): bool
    {
        return $this->query($company)->get()->contains(
            fn (Invite $invite) => strtolower((string) $this->email($invite)) === strtolower($email) && !$this->hasExpired($invite)
        );
    }

    public function create(Company $company, User $user, ?Role $role, User $actor): Invite
    {
        $invite = new Invite([
            'company_uuid'    => $company->uuid,
            'created_by_uuid' => $actor->uuid,
            'subject_uuid'    => $company->uuid,
            'subject_type'    => Utils::getMutationType($company),
            'protocol'        => 'email',
            'recipients'      => [$user->email],
            'reason'          => self::REASON,
            'meta'            => array_filter(['role_uuid' => $role?->id]),
        ]);
        // Not fillable on core-api's model.
        $invite->expires_at = $this->expiry();
        $invite->save();

        return $invite;
    }

    /**
     * Emails the invitation. False when the mail could not be handed over, so that the admin is
     * told instead of losing what they just saved.
     */
    public function deliver(Invite $invite, User $user): bool
    {
        try {
            $user->notify(new UserInvited($invite));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /**
     * Sends an invitation again, under the sender's name, and starts its time over.
     */
    public function resend(Company $company, string $id, User $actor): bool
    {
        $invite = $this->find($company, $id);
        $email  = $this->email($invite);
        $user   = $email ? User::where('email', $email)->first() : null;

        if (!$user) {
            throw new OrganizationException('The account this invitation was sent to no longer exists. Revoke it and invite the person again.');
        }

        $invite->created_by_uuid = $actor->uuid;
        $invite->expires_at      = $this->expiry();
        $invite->save();
        // The relations may still be the previous sender's.
        $sent = $this->deliver($invite->unsetRelations(), $user);

        $this->activity->record($actor, $company, 'Organization invitation sent again', ['attributes' => ['email' => $email]], 'updated', $user);

        return $sent;
    }

    public function revoke(Company $company, string $id, User $actor): void
    {
        $invite = $this->find($company, $id);
        $email  = $this->email($invite);
        $invite->delete();

        $this->activity->record($actor, $company, 'Organization invitation revoked', ['attributes' => ['email' => $email]], 'deleted');
    }

    private function find(Company $company, string $id): Invite
    {
        $invite = $this->query($company)->where('uuid', $id)->first();

        if (!$invite) {
            throw new OrganizationException('This invitation was already accepted or revoked.', 404);
        }

        return $invite;
    }

    private function query(Company $company)
    {
        return Invite::withoutGlobalScope(ExpiryScope::class)->where('company_uuid', $company->uuid)->where('reason', self::REASON);
    }

    private function email(Invite $invite): ?string
    {
        return collect((array) $invite->recipients)->first();
    }

    private function hasExpired(Invite $invite): bool
    {
        return $invite->expires_at && Carbon::parse($invite->expires_at)->isPast();
    }

    private function expiry(): Carbon
    {
        return Carbon::now()->addHours(config('organizations.invitation_hours', 168));
    }
}
