<?php

namespace Tests\Feature\Organizations;

use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\Invite;
use sum_logistics\Models\User;
use sum_logistics\Notifications\UserInvited;

/**
 * Members of an organization, their roles, and the invitations to join it.
 */
class OrganizationMembersTest extends OrganizationTestCase
{
    private Company $other;

    private string $dispatcher;

    private string $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->other      = $this->organization('Other', ['timezone' => 'Asia/Singapore', 'country' => 'SG']);
        $this->dispatcher = $this->role('Dispatcher');
        $this->manager    = $this->role('Manager', $this->other);
    }

    private function members(string $method = 'GET', string $path = '', array $data = []): TestResponse
    {
        return $this->admin($method, "/{$this->other->public_id}/members{$path}", $data);
    }

    private function invitations(string $method = 'GET', string $path = ''): TestResponse
    {
        return $this->admin($method, "/{$this->other->public_id}/invitations{$path}");
    }

    public function test_members_have_their_role_and_status_in_this_organization(): void
    {
        $mia = $this->person('Mia Member', ['company_uuid' => $this->headOffice->uuid]);
        $this->membership($mia, $this->headOffice, $this->dispatcher);
        $this->membership($mia, $this->other, $this->manager);
        DB::connection('mysql')->table('companies')->where('uuid', $this->other->uuid)->update(['owner_uuid' => $mia->uuid]);

        $dan = $this->membership($this->person('Dan Driver', ['type' => 'driver']), $this->other);
        DB::connection('mysql')->table('company_users')->where('uuid', $dan->uuid)->update(['status' => 'inactive']);
        $this->membership($this->person('Gone Girl', ['deleted_at' => now()->toDateTimeString()]), $this->other);

        $rows = $this->members('GET', '?sort=name')->assertOk()->json('users');

        $this->assertSame([['Dan Driver', 'inactive', null, false, true], ['Mia Member', 'active', 'Manager', true, false]], array_map(
            fn ($row) => [$row['name'], $row['membership']['status'], $row['membership']['role_name'], $row['membership']['is_owner'], $row['membership']['is_managed']],
            $rows
        ));
        $this->assertSame(['active', false], [$rows[0]['status'], $rows[0]['two_factor_enabled']], 'the account itself is active');
    }

    public function test_members_can_be_searched_filtered_and_paged(): void
    {
        foreach (['Ann', 'Ben', 'Cas'] as $name) {
            $this->membership($this->person($name), $this->other, $name === 'Cas' ? $this->manager : $this->dispatcher);
        }

        $names = fn (string $query) => array_column($this->members('GET', $query)->assertOk()->json('users'), 'name');
        $this->assertSame(['Cas', 'Ben', 'Ann'], $names('?sort=-name'));
        $this->assertSame(['Ben'], $names('?query=ben@'));
        $this->assertSame(['Cas'], $names("?role={$this->manager}"));
        $this->assertSame([], $names('?status=inactive'));
        $this->assertSame(['Cas'], $names('?sort=name&limit=2&page=2'));
        $this->assertSame(['Ann', 'Ben', 'Cas'], $names('?sort=password'), 'an unknown sort is ignored');
        $this->members('GET', '?limit=2')->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);
    }

    public function test_the_roles_are_the_organizations_own_and_the_platforms(): void
    {
        $this->role('Elsewhere', $this->headOffice);

        $roles = $this->admin('GET', "/{$this->other->public_id}/roles")->assertOk()->json('roles');

        $this->assertSame([['Manager', true], ['Administrator', false], ['Dispatcher', false]], array_map(fn ($role) => [$role['name'], $role['custom']], $roles));
    }

    public function test_an_existing_account_is_added_at_once(): void
    {
        $mia = $this->person('Mia Member', [], $this->headOffice);

        $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager])->assertCreated()
            ->assertJson(['user' => ['email' => 'mia.member@example.com'], 'joined' => true, 'invited' => false]);

        $this->assertSame('Manager', $this->roleOf($mia, $this->other));
        $this->assertSame($this->headOffice->uuid, $mia->refresh()->company_uuid, 'stays signed in to the same organization');
        $this->assertSame(['Organization user added'], $this->activityOf($this->other));
        Notification::assertNothingSent();

        $this->assertRefused('Mia Member is already a member of this organization.', $this->members('POST', '', ['email' => 'MIA.member@example.com', 'role' => $this->manager]));
    }

    public function test_someone_without_an_organization_starts_in_this_one(): void
    {
        $archived = $this->organization('Gone', ['deleted_at' => now()->toDateTimeString()]);
        $loose    = $this->person('Lou Loose', ['company_uuid' => $archived->uuid]);

        $this->members('POST', '', ['user' => $loose->uuid, 'role' => $this->dispatcher])->assertCreated();

        $this->assertSame($this->other->uuid, $loose->refresh()->company_uuid);
    }

    public function test_an_existing_account_can_be_invited_instead(): void
    {
        $mia = $this->person('Mia Member', [], $this->headOffice);

        $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager, 'invite' => true])->assertCreated()->assertJson(['joined' => false, 'invited' => true, 'invitation_sent' => true]);

        $this->assertNull(CompanyUser::where(['company_uuid' => $this->other->uuid, 'user_uuid' => $mia->uuid])->first());
        $invite = Invite::where('company_uuid', $this->other->uuid)->firstOrFail();
        $this->assertSame([['mia.member@example.com'], $this->manager, $this->admin->uuid, $this->other->uuid], [(array) $invite->recipients, $invite->getMeta('role_uuid'), $invite->created_by_uuid, $invite->subject_uuid]);
        $this->assertTrue($invite->subject->is($this->other), 'core-api finds the organization when the invitation is accepted');
        Notification::assertSentTo($mia, UserInvited::class);

        $this->assertRefused('mia.member@example.com has already been invited to this organization.', $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager, 'invite' => true]));

        // An invitation that ran out does not stand in the way.
        $invite->expires_at = Carbon::now()->subMinute();
        $invite->save();
        $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager, 'invite' => true])->assertCreated();
    }

    public function test_a_new_email_address_gets_an_account_and_an_invitation(): void
    {
        $this->members('POST', '', ['email' => 'New@Example.com', 'name' => 'Nia New', 'phone' => '+6563333333', 'role' => $this->manager])->assertCreated()->assertJson(['joined' => true, 'invited' => true]);

        $nia = User::where('email', 'new@example.com')->firstOrFail();
        $this->assertSame(['Nia New', 'pending', 'user', $this->other->uuid, 'Asia/Singapore'], [$nia->name, $nia->status, $nia->type, $nia->company_uuid, $nia->timezone]);
        $this->assertSame('Manager', $this->roleOf($nia, $this->other));
        Notification::assertSentTo($nia, UserInvited::class);
    }

    public function test_a_person_can_be_added_as_the_owner(): void
    {
        $mia = $this->person('Mia Member', [], $this->headOffice);

        $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager, 'owner' => true, 'invite' => true])->assertCreated()->assertJson(['joined' => true]);

        $this->assertSame([$mia->uuid, 'Administrator'], [$this->other->refresh()->owner_uuid, $this->roleOf($mia, $this->other)]);
    }

    public function test_what_cannot_be_added(): void
    {
        $mia       = $this->person('Mia Member', [], $this->headOffice);
        $customer  = $this->person('Cy Customer', ['type' => 'customer']);
        $elsewhere = $this->role('Elsewhere', $this->headOffice);

        $this->assertRefused('Select a role for this person.', $this->members('POST', '', ['user' => $mia->uuid]));
        $this->assertRefused('The selected role is not available in this organization.', $this->members('POST', '', ['user' => $mia->uuid, 'role' => $elsewhere]));
        $this->assertRefused('Choose a person or enter an email address.', $this->members('POST', '', ['role' => $this->manager]));
        $this->assertRefused('Enter the name of the new person.', $this->members('POST', '', ['email' => 'new@example.com', 'role' => $this->manager]));
        $this->assertRefused('Cy Customer is a customer account, managed from its own profile. Use another email address.', $this->members('POST', '', ['user' => $customer->uuid, 'role' => $this->manager]));
        $this->assertRefused('Organization not found.', $this->admin('POST', '/company_none/members', ['user' => $mia->uuid, 'role' => $this->manager]), 404);

        $this->assertSame(0, CompanyUser::where('company_uuid', $this->other->uuid)->count());
    }

    public function test_changing_a_role(): void
    {
        $mia = $this->person('Mia Member');
        $this->membership($mia, $this->headOffice, $this->dispatcher);
        $this->membership($mia, $this->other, $this->dispatcher);

        $this->members('PATCH', "/{$mia->uuid}", ['role' => $this->manager])->assertOk()->assertJsonPath('user.membership.role_name', 'Manager');

        $this->assertSame(['Manager', 'Dispatcher'], [$this->roleOf($mia, $this->other), $this->roleOf($mia, $this->headOffice)], 'only in this organization');
        $this->assertSame(['Organization user role changed'], $this->activityOf($this->other));

        $stranger = $this->person('Sam Stranger', [], $this->headOffice);
        $driver   = $this->person('Dan Driver', ['type' => 'driver'], $this->other);
        $this->assertRefused('This person is not a member of the organization.', $this->members('PATCH', "/{$stranger->uuid}", ['role' => $this->manager]), 404);
        $this->assertRefused('Drivers, customers and contacts are managed from their own profile and have no console role.', $this->members('PATCH', "/{$driver->uuid}", ['role' => $this->manager]));

        DB::connection('mysql')->table('companies')->where('uuid', $this->other->uuid)->update(['owner_uuid' => $mia->uuid]);
        $this->assertRefused('The owner is always an Administrator. Transfer ownership before changing this role.', $this->members('PATCH', "/{$mia->uuid}", ['role' => $this->dispatcher]));
    }

    public function test_invitations_can_be_listed_sent_again_and_revoked(): void
    {
        $mia = $this->person('Mia Member', [], $this->headOffice);
        $this->members('POST', '', ['user' => $mia->uuid, 'role' => $this->manager, 'invite' => true])->assertCreated();
        $this->members('POST', '', ['email' => 'new@example.com', 'name' => 'Nia New', 'role' => $this->dispatcher])->assertCreated();
        DB::connection('mysql')->table('invites')->where('recipients', 'like', '%mia%')->update(['expires_at' => now()->subDay()->toDateTimeString(), 'created_by_uuid' => null]);

        $rows = $this->invitations()->assertOk()->json('invitations');
        $this->assertSame([
            ['new@example.com', 'Nia New', 'Dispatcher', 'pending', true, 'Ada Admin'],
            ['mia.member@example.com', 'Mia Member', 'Manager', 'expired', false, null],
        ], array_map(fn ($row) => [$row['email'], $row['name'], $row['role'], $row['status'], $row['is_member'], $row['invited_by']], $rows));
        $this->assertArrayNotHasKey('code', $rows[0], 'the code signs people in');

        $this->invitations('POST', "/{$rows[1]['id']}/resend")->assertOk()->assertExactJson(['sent' => true]);
        $this->assertSame('pending', $this->invitations()->json('invitations.1.status'));
        Notification::assertSentToTimes($mia, UserInvited::class, 2);

        $this->invitations('DELETE', "/{$rows[1]['id']}")->assertOk();
        $this->invitations()->assertJsonCount(1, 'invitations');
        $this->assertRefused('This invitation was already accepted or revoked.', $this->invitations('DELETE', "/{$rows[1]['id']}"), 404);
        $this->assertRefused('This invitation was already accepted or revoked.', $this->admin('DELETE', "/{$this->headOffice->uuid}/invitations/{$rows[0]['id']}"), 404);
    }

    public function test_a_failing_mail_server_does_not_lose_the_member(): void
    {
        $dispatcher = \Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('send')->andThrow(new \RuntimeException('No mail server'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        $this->members('POST', '', ['email' => 'new@example.com', 'name' => 'Nia New', 'role' => $this->manager])->assertCreated()->assertJson(['joined' => true, 'invited' => true, 'invitation_sent' => false]);

        $this->assertSame('Manager', $this->roleOf(User::where('email', 'new@example.com')->firstOrFail(), $this->other));
    }
}
