<?php

namespace Tests\Feature\Statistics;

use App\Statistics\StatisticsAccess;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use sum_logistics\Models\User;
use Tests\TestCase;

/**
 * Who may see which statistics: the same answer core-api's AuthorizationGuard gives for the
 * section's list endpoint.
 */
class StatisticsAccessTest extends TestCase
{
    use BuildsStatisticsDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useStatisticsDatabase();
    }

    /**
     * A user whose granted permissions are those named, instead of their roles' and policies'.
     */
    private function user(string $type, array $granted = []): User
    {
        $user = new class () extends User {
            public array $granted = [];

            public array $asked = [];

            public function doesntHavePermissions(Collection|array $permissions): bool
            {
                $names       = collect($permissions)->pluck('name')->all();
                $this->asked = $names;

                return !array_intersect($names, $this->granted);
            }
        };
        $user->type    = $type;
        $user->granted = $granted;

        return $user;
    }

    private function permissions(string ...$names): void
    {
        foreach ($names as $name) {
            $this->row('permissions', ['name' => $name, 'guard_name' => 'sanctum']);
        }
    }

    public function test_nobody_signed_in_sees_nothing(): void
    {
        $this->assertSame([], (new StatisticsAccess())->sectionsFor(null));
    }

    public function test_an_admin_sees_everything_without_a_permission_lookup(): void
    {
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $this->assertSame(['orders', 'payments', 'invoices', 'users'], (new StatisticsAccess())->sectionsFor($this->user('admin')));
        $this->assertSame(0, $queries);
    }

    public function test_resources_no_permission_names_are_open(): void
    {
        $this->assertSame(['orders', 'payments', 'invoices', 'users'], (new StatisticsAccess())->sectionsFor($this->user('user')));
    }

    public function test_a_guarded_resource_needs_its_list_permission_or_a_wildcard(): void
    {
        $this->permissions('fleet-ops list order', 'fleet-ops view order', 'ledger list invoice', 'ledger * transaction', 'iam *', 'iam list user');
        $access = new StatisticsAccess();

        $this->assertSame([], $access->sectionsFor($this->user('user')));
        $this->assertSame(['orders'], $access->sectionsFor($this->user('user', ['fleet-ops list order'])));
        $this->assertSame(['payments'], $access->sectionsFor($this->user('user', ['ledger * transaction'])));
        $this->assertSame(['users'], $access->sectionsFor($this->user('user', ['iam *'])));
        $this->assertSame([], $access->sectionsFor($this->user('user', ['fleet-ops view order'])), 'viewing one order is not listing them');

        $user = $this->user('user');
        $access->allows($user, 'users');
        $this->assertEqualsCanonicalizing(['iam *', 'iam list user'], $user->asked, 'only permissions that exist are asked about');
    }

    public function test_a_guarded_resource_without_its_own_permissions_is_open_as_the_guard_leaves_it(): void
    {
        // "transaction" is guarded by FleetOps here, but Ledger names no permission for it.
        $this->permissions('fleet-ops list transaction');

        $this->assertTrue((new StatisticsAccess())->allows($this->user('user'), 'payments'));
    }

    public function test_an_unknown_section_is_never_allowed(): void
    {
        $this->assertFalse((new StatisticsAccess())->allows($this->user('admin'), 'places'));
    }
}
