<?php

namespace Tests\Feature\Organizations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use sum_logistics\Events\UserCreatedNewCompany;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\User;
use sum_logistics\Notifications\UserInvited;

/**
 * Creating, editing, archiving and looking over organizations.
 */
class OrganizationAdminTest extends OrganizationTestCase
{
    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();

        parent::tearDown();
    }

    public function test_only_system_admins_get_through(): void
    {
        $member = $this->person('Mia Member', [], $this->headOffice);
        $id     = $this->headOffice->public_id;

        foreach ([
            ['GET', '/summary'], ['GET', '/archived'], ['GET', '/people'], ['POST', ''], ['POST', '/bulk'],
            ['GET', "/{$id}"], ['PATCH', "/{$id}"], ['DELETE', "/{$id}"], ['POST', "/{$id}/restore"],
            ['GET', "/{$id}/members"], ['POST', "/{$id}/members"], ['PATCH', "/{$id}/members/{$member->uuid}"], ['GET', "/{$id}/roles"],
            ['GET', "/{$id}/invitations"], ['POST', "/{$id}/invitations/x/resend"], ['DELETE', "/{$id}/invitations/x"],
        ] as [$method, $path]) {
            $this->assertSame(401, $this->requestAs(null, $method, 'admin/organizations' . $path)->getStatusCode(), "{$method} {$path} signed out");
            $this->assertSame(403, $this->requestAs($member, $method, 'admin/organizations' . $path)->getStatusCode(), "{$method} {$path} as a member");
        }

        $this->assertSame('Head office', $this->headOffice->refresh()->name);
    }

    public function test_the_public_api_has_no_such_routes(): void
    {
        $this->assertSame(404, $this->withToken($this->admin->createToken('test')->plainTextToken)->getJson('/v1/admin/organizations/summary')->getStatusCode());
    }

    public function test_the_summary(): void
    {
        Carbon::setTestNow('2026-12-09 12:00:00');
        CarbonImmutable::setTestNow('2026-12-09 12:00:00');
        DB::connection('mysql')->table('companies')->where('uuid', $this->headOffice->uuid)->update(['created_at' => '2024-01-05 00:00:00', 'country' => 'SG']);

        $mia = $this->person('Mia Member');
        $big = $this->organization('Big', ['country' => 'SG', 'plan' => 'pro', 'created_at' => '2026-12-01 00:00:00', 'trial_ends_at' => '2026-12-12 23:59:59']);
        $this->membership($mia, $this->headOffice);
        $this->membership($mia, $big);
        $this->membership($this->person('Noa New'), $big);
        $this->organization('Paused', ['status' => 'inactive', 'created_at' => '2026-10-20 00:00:00', 'trial_ends_at' => '2026-11-01 00:00:00']);
        $this->organization('Stopped', ['status' => 'suspended', 'country' => 'US', 'created_at' => '2026-12-08 00:00:00']);
        $this->organization('Empty', ['status' => 'active', 'owner_uuid' => null, 'onboarding_completed_at' => null, 'created_at' => '2026-11-30 22:00:00']);
        $this->organization('Gone', ['deleted_at' => '2026-12-02 00:00:00', 'created_at' => '2026-12-01 00:00:00']);

        $summary = $this->admin('GET', '/summary?timezone=Asia/Tokyo')->assertOk()->json();

        $this->assertSame([
            'total' => 5, 'active' => 3, 'inactive' => 1, 'suspended' => 1, 'other_status' => 0, 'missing_owner' => 1, 'onboarding' => 1, 'needs_attention' => 3,
            'new' => 3, 'new_previous' => 1, 'trials' => 1, 'trials_ending_soon' => 1, 'trials_ended' => 1, 'archived' => 1, 'members' => 3,
        ], $summary['totals']);

        // The 30th of November at 22:00 UTC is already December in Tokyo.
        $this->assertSame(['2026-01-01', '2026-12-01'], [$summary['growth']['months'][0], $summary['growth']['months'][11]]);
        $this->assertSame([0, 0, 0, 0, 0, 0, 0, 0, 0, 1, 0, 3], $summary['growth']['created']);
        $this->assertSame([1, 1, 1, 1, 1, 1, 1, 1, 1, 2, 2, 5], $summary['growth']['total']);

        $this->assertEqualsCanonicalizing([['value' => 'SG', 'count' => 2], ['value' => null, 'count' => 2], ['value' => 'US', 'count' => 1]], $summary['countries']);
        $this->assertSame([['value' => null, 'count' => 4], ['value' => 'pro', 'count' => 1]], $summary['plans']);
        $this->assertSame([['Big', 2], ['Head office', 2]], array_map(fn ($row) => [$row['name'], $row['members']], $summary['largest']));
        $this->assertSame(['Stopped', 'Big', 'Empty', 'Paused', 'Head office'], array_column($summary['recent'], 'name'));
        $this->assertSame([
            'Stopped' => ['status'], 'Big' => ['trial_ending'], 'Empty' => ['missing_owner', 'onboarding'], 'Paused' => ['status', 'trial_ended'],
        ], array_column($summary['attention'], 'reasons', 'name'));
    }

    public function test_the_rest_of_a_long_group_list_is_added_up(): void
    {
        foreach (['AA', 'BB', 'CC', 'DD', 'EE', 'FF', 'GG', 'HH'] as $country) {
            $this->organization($country, ['country' => $country]);
            $this->organization($country . '2', ['country' => $country]);
        }

        $countries = $this->admin('GET', '/summary')->json('countries');

        $this->assertCount(7, $countries);
        $this->assertSame(['value' => null, 'count' => 5, 'rest' => true], $countries[6]);
    }

    public function test_an_organization_without_an_owner(): void
    {
        $response = $this->admin('POST', '', [
            'name' => 'Northwind', 'description' => 'Freight', 'phone' => '+6560000000', 'website_url' => 'https://northwind.example', 'type' => 'carrier',
            'currency' => 'sgd', 'country' => 'sg', 'timezone' => 'Asia/Singapore', 'plan' => 'pro', 'trial_ends_at' => '2026-12-31', 'status' => 'inactive',
        ])->assertCreated();

        $company = Company::where('name', 'Northwind')->firstOrFail();
        $this->assertSame($company->public_id, $response->json('company.public_id'));
        $this->assertSame(
            ['Freight', '+6560000000', 'https://northwind.example', 'carrier', 'SGD', 'SG', 'Asia/Singapore', 'pro', '2026-12-31 23:59:59', 'inactive', null],
            [$company->description, $company->phone, $company->website_url, $company->type, $company->currency, $company->country, $company->timezone, $company->plan, $company->trial_ends_at->toDateTimeString(), $company->status, $company->owner_uuid]
        );
        $this->assertNotNull($company->onboarding_completed_at);
        $this->assertSame([false, false], [$response->json('invited'), $response->json('invitation_sent')]);
        $this->assertSame(['Organization created'], $this->activityOf($company));
        Notification::assertNothingSent();
    }

    public function test_a_new_owner_gets_an_account_and_an_invitation(): void
    {
        $response = $this->admin('POST', '', ['name' => 'Northwind', 'onboarding_completed' => false, 'owner' => ['name' => 'Olga Owner', 'email' => 'Olga@Example.com', 'phone' => '+6561111111']])->assertCreated();

        $company = Company::where('name', 'Northwind')->firstOrFail();
        $olga    = User::where('email', 'olga@example.com')->firstOrFail();
        $this->assertSame([true, true], [$response->json('invited'), $response->json('invitation_sent')]);
        $this->assertSame([$olga->uuid, null], [$company->owner_uuid, $company->onboarding_completed_at]);
        $this->assertSame(['pending', 'user', $company->uuid], [$olga->status, $olga->type, $olga->company_uuid]);
        $this->assertSame('Administrator', $this->roleOf($olga, $company));
        Notification::assertSentTo($olga, UserInvited::class, fn (UserInvited $notification) => $notification->sender->is($this->admin) && $notification->company->is($company));
        Event::assertDispatched(UserCreatedNewCompany::class);
    }

    public function test_an_existing_owner_joins_without_leaving_where_they_are(): void
    {
        $member = $this->person('Mia Member', [], $this->headOffice);

        foreach ([['user' => $member->uuid], ['email' => 'mia.member@example.com', 'name' => 'Ignored']] as $index => $owner) {
            $this->admin('POST', '', ['name' => "Northwind {$index}", 'owner' => $owner])->assertCreated()->assertJson(['invited' => false]);

            $company = Company::where('name', "Northwind {$index}")->firstOrFail();
            $this->assertSame([$member->uuid, 'Administrator'], [$company->owner_uuid, $this->roleOf($member, $company)]);
        }

        $this->assertSame([$this->headOffice->uuid, 'Mia Member'], [$member->refresh()->company_uuid, $member->name]);
        Notification::assertNothingSent();
    }

    public function test_an_organization_is_not_half_created(): void
    {
        $this->person('Dan Driver', ['type' => 'driver'], $this->headOffice);
        $this->person('Pat Phone', ['phone' => '+6562222222']);

        $this->assertRefused('The name field is required.', $this->admin('POST', '', []));
        $this->assertRefused('The website must be a valid URL.', $this->admin('POST', '', ['name' => 'X', 'website_url' => 'northwind']));
        $this->assertRefused('The owner email must be a valid email address.', $this->admin('POST', '', ['name' => 'X', 'owner' => ['name' => 'O', 'email' => 'o']]));
        $this->assertRefused('The owner name field is required when owner email is present.', $this->admin('POST', '', ['name' => 'X', 'owner' => ['email' => 'o@example.com']]));
        $this->assertRefused('The selected person was not found.', $this->admin('POST', '', ['name' => 'X', 'owner' => ['user' => 'nobody']]), 404);
        $this->assertRefused('Dan Driver is a driver account, managed from its own profile. Use another email address.', $this->admin('POST', '', ['name' => 'X', 'owner' => ['name' => 'Dan', 'email' => 'dan.driver@example.com']]));
        $this->assertRefused('Another account already uses this phone number.', $this->admin('POST', '', ['name' => 'X', 'owner' => ['name' => 'O', 'email' => 'o@example.com', 'phone' => '+6562222222']]));

        $this->assertSame(1, Company::query()->count());
        $this->assertNull(User::where('email', 'o@example.com')->first());
    }

    public function test_any_organization_can_be_edited(): void
    {
        $other = $this->organization('Other', ['plan' => 'pro', 'trial_ends_at' => '2026-12-31 10:00:00', 'phone' => '1']);

        $this->admin('PATCH', "/{$other->public_id}", ['name' => 'Renamed', 'country' => 'us', 'plan' => '', 'owner_uuid' => 'x', 'status' => 'suspended', 'uuid' => 'x'])
            ->assertOk()->assertJson(['company' => ['name' => 'Renamed', 'country' => 'US', 'plan' => null]]);

        $saved = $other->fresh();
        // Not editable here, or left out of the request.
        $this->assertSame([$other->owner_uuid, null, '2026-12-31 10:00:00', '1'], [$saved->owner_uuid, $saved->status, $saved->trial_ends_at->toDateTimeString(), $saved->phone]);

        $this->admin('PATCH', "/{$other->uuid}", ['name' => 'Renamed'])->assertOk();
        $this->assertSame(['Organization details updated'], $this->activityOf($other), 'saving without a change is not an activity');

        $this->assertRefused('The name field must have a value.', $this->admin('PATCH', "/{$other->uuid}", ['name' => '']));
        $this->assertRefused('The timezone must be a valid timezone.', $this->admin('PATCH', "/{$other->uuid}", ['timezone' => 'Mars']));
        $this->assertRefused('Organization not found.', $this->admin('PATCH', '/company_none', ['name' => 'X']), 404);
    }

    public function test_archiving_and_restoring(): void
    {
        $other = $this->organization('Other', ['meta' => json_encode(['kept' => 1])]);
        $both  = $this->person('Bo Both', [], $other, $this->headOffice);
        $only  = $this->person('Oli Only', [], $other);
        $owner = $this->person('Olga Owner');
        DB::connection('mysql')->table('companies')->where('uuid', $other->uuid)->update(['owner_uuid' => $owner->uuid]);

        $this->admin('DELETE', "/{$other->public_id}", ['reason' => 'Contract ended'])->assertOk();

        $this->assertTrue(Company::withTrashed()->where('uuid', $other->uuid)->first()->trashed());
        $this->assertSame([$this->headOffice->uuid, $other->uuid], [$both->refresh()->company_uuid, $only->refresh()->company_uuid]);
        $this->assertSame(2, CompanyUser::where('company_uuid', $other->uuid)->count(), 'memberships stay for a restore');

        $row = $this->admin('GET', '/archived?query=olga')->assertOk()->assertJsonPath('meta.total', 1)->json('organizations.0');
        $this->assertSame(['Other', 2, 'Ada Admin', 'Contract ended', 'Olga Owner'], [$row['name'], $row['members_count'], $row['archived_by'], $row['archived_reason'], $row['owner']['name']]);
        $this->admin('GET', '/archived?query=zzz')->assertJsonPath('meta.total', 0);
        $this->admin('GET', "/{$other->public_id}")->assertOk()->assertJsonPath('organization.name', 'Other')->assertJsonPath('archive.archived_reason', 'Contract ended')->assertJsonPath('usage.users_count', 2);
        $this->assertRefused('Organization not found.', $this->admin('PATCH', "/{$other->public_id}", ['name' => 'X']), 404);

        $this->admin('POST', "/{$other->public_id}/restore")->assertOk()->assertJsonPath('company.name', 'Other');

        $this->assertFalse($other->refresh()->trashed());
        $this->assertSame(['kept' => 1], (array) $other->meta);
        $this->admin('GET', '/archived')->assertJsonPath('meta.total', 0);
        $this->admin('GET', "/{$other->public_id}")->assertJsonPath('archive', null);
        $this->assertSame(['Organization archived', 'Organization restored'], $this->activityOf($other));
    }

    public function test_an_archive_may_not_lock_an_admin_out(): void
    {
        $other = $this->organization('Other');
        $this->person('Al Admin', ['type' => 'admin'], $other);

        $this->assertRefused('You are signed in to this organization. Switch to another one before archiving it.', $this->admin('DELETE', "/{$this->headOffice->uuid}"));
        $this->assertRefused('Al Admin is a system admin who belongs to no other organization. Add them to one before archiving this one.', $this->admin('DELETE', "/{$other->uuid}"));
        $this->assertSame(0, Company::onlyTrashed()->count());
    }

    public function test_an_action_on_several_organizations(): void
    {
        $one = $this->organization('One');
        $two = $this->organization('Two', ['status' => 'inactive']);

        $this->admin('POST', '/bulk', ['action' => 'suspend', 'organizations' => [$one->uuid, $two->public_id, $one->uuid]])->assertOk()->assertExactJson(['done' => 2, 'failed' => []]);
        $this->assertSame(['suspended', 'suspended'], [$one->refresh()->status, $two->refresh()->status]);

        $this->admin('POST', '/bulk', ['action' => 'activate', 'organizations' => [$one->uuid]])->assertOk();
        $this->assertNull($one->refresh()->status, 'core-api keeps active as null');

        $result = $this->admin('POST', '/bulk', ['action' => 'archive', 'organizations' => [$this->headOffice->uuid, $two->uuid, 'nowhere'], 'reason' => 'Cleanup'])->assertOk()->json();
        $this->assertSame(1, $result['done']);
        $this->assertSame(['Head office', null], array_column($result['failed'], 'name'));
        $this->assertSame('Organization not found.', $result['failed'][1]['error']);

        $this->admin('POST', '/bulk', ['action' => 'restore', 'organizations' => [$two->uuid]])->assertOk()->assertJson(['done' => 1]);
        $this->assertFalse($two->refresh()->trashed());

        $this->assertSame(422, $this->admin('POST', '/bulk', ['action' => 'destroy', 'organizations' => [$one->uuid]])->getStatusCode());
        $this->assertSame(422, $this->admin('POST', '/bulk', ['action' => 'suspend', 'organizations' => []])->getStatusCode());
    }

    public function test_finding_people(): void
    {
        $other  = $this->organization('Other');
        $member = $this->person('Mia Member', [], $this->headOffice, $other);
        $this->person('Mia Driver', ['type' => 'driver'], $this->headOffice);
        $this->person('Mia Loose');

        $people = $this->admin('GET', "/people?query=mia&organization={$other->public_id}")->assertOk()->json('people');

        $this->assertSame([['Mia Loose', 0, false], ['Mia Member', 2, true]], array_map(fn ($row) => [$row['name'], $row['organizations'], $row['is_member']], $people));
        $this->admin('GET', '/people?query=' . $member->email)->assertJsonCount(1, 'people')->assertJsonPath('people.0.is_member', false);
        $this->admin('GET', '/people')->assertJsonCount(3, 'people');
    }
}
