<?php

namespace Tests\Feature\Organizations;

use App\Http\Middleware\EnsureOrganizationIsOpen;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use sum_logistics\Models\Company;
use sum_logistics\Models\User;

/**
 * Members and API keys of a suspended or archived organization are kept out.
 */
class ClosedOrganizationTest extends OrganizationTestCase
{
    private const PAGE = 'dashboard/statistics?start=2026-01-02&end=2026-01-01';

    /**
     * 422 (the period is the wrong way round) when the request reaches its controller.
     */
    private function statusFor(User $user): int
    {
        return $this->requestAs($user, 'GET', self::PAGE)->getStatusCode();
    }

    private function change(Company $company, array $values): void
    {
        Company::withTrashed()->where('uuid', $company->uuid)->update($values);
    }

    public function test_members_of_a_suspended_organization_are_kept_out(): void
    {
        $other  = $this->organization('Other');
        $member = $this->person('Mia Member', [], $other);
        $this->assertSame(422, $this->statusFor($member));

        $this->change($other, ['status' => 'suspended']);
        $response = $this->requestAs($member, 'GET', self::PAGE);
        $this->assertRefused('This organization is suspended. Contact your administrator.', $response, 403);
        $this->assertSame('organization_closed', $response->json('code'));

        $this->change($other, ['status' => 'inactive']);
        $this->assertSame(422, $this->statusFor($member), 'inactive is a label, not a lock');
    }

    public function test_members_of_an_archived_organization_are_kept_out(): void
    {
        $other  = $this->organization('Other', ['deleted_at' => now()->toDateTimeString()]);
        $member = $this->person('Mia Member', [], $other);

        $response = $this->requestAs($member, 'GET', self::PAGE);

        $this->assertRefused('This organization has been archived. Contact your administrator.', $response, 403);
        $this->assertSame('organization_archived', $response->json('code'));
    }

    public function test_they_can_still_switch_organization(): void
    {
        $other  = $this->organization('Other', ['status' => 'suspended']);
        $member = $this->person('Mia Member', [], $other, $this->headOffice);

        $this->requestAs($member, 'GET', 'auth/organizations')->assertOk()->assertJsonCount(2);
        $this->requestAs($member, 'POST', 'auth/switch-organization', ['next' => $this->headOffice->uuid])->assertOk();

        $member = $member->fresh();
        $this->assertSame($this->headOffice->uuid, $member->company_uuid);
        $this->assertSame(422, $this->statusFor($member));
    }

    public function test_the_console_can_ask_whether_the_organization_is_open(): void
    {
        $other  = $this->organization('Other');
        $member = $this->person('Mia Member', [], $other);
        $ask    = fn (User $user) => $this->requestAs($user, 'GET', 'auth/organization-access')->assertOk();

        $ask($member)->assertExactJson(['open' => true, 'message' => null]);

        $this->change($other, ['status' => 'suspended']);
        $ask($member)->assertExactJson(['open' => false, 'message' => 'This organization is suspended. Contact your administrator.']);
        $ask($this->admin)->assertJson(['open' => true]);

        config(['organizations.enforce_access' => false]);
        $ask($member)->assertJson(['open' => true]);
    }

    public function test_system_admins_are_never_kept_out(): void
    {
        $this->change($this->headOffice, ['status' => 'suspended']);

        $this->assertSame(422, $this->statusFor($this->admin));
        $this->admin('POST', '/bulk', ['action' => 'activate', 'organizations' => [$this->headOffice->uuid]])->assertOk();
    }

    public function test_it_can_be_turned_off(): void
    {
        $other  = $this->organization('Other', ['status' => 'suspended']);
        $member = $this->person('Mia Member', [], $other);

        config(['organizations.closed_statuses' => ['inactive']]);
        $this->assertSame(422, $this->statusFor($member));

        config(['organizations.closed_statuses' => ['suspended'], 'organizations.enforce_access' => false]);
        $this->assertSame(422, $this->statusFor($member));
    }

    public function test_api_keys_of_a_closed_organization_stop_working_whoever_made_them(): void
    {
        $this->change($this->headOffice, ['status' => 'suspended']);
        session(['company' => $this->headOffice->uuid]);
        $request = Request::create('/v1/orders');
        $request->setUserResolver(fn () => $this->admin);
        $status = fn () => app(EnsureOrganizationIsOpen::class)->handle($request, fn () => response('ok'), 'api')->getStatusCode();

        $this->assertSame(403, $status());
        $this->change($this->headOffice, ['status' => null]);
        $this->assertSame(200, $status());
    }

    public function test_it_runs_once_the_organization_is_known(): void
    {
        $groups = Route::getMiddlewareGroups();

        $this->assertSame(EnsureOrganizationIsOpen::class, last($groups['sum_logistics.protected']));
        $this->assertSame(EnsureOrganizationIsOpen::class . ':api', last($groups['sum_logistics.api']));
        $this->assertContains('auth:sanctum', $groups['sum_logistics.protected']);
    }
}
