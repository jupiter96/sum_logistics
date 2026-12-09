<?php

namespace Tests\Feature\Organizations;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use sum_logistics\Events\ResourceLifecycleEvent;
use sum_logistics\Events\UserCreatedNewCompany;
use sum_logistics\Models\Company;
use sum_logistics\Models\CompanyUser;
use sum_logistics\Models\User;
use Tests\TestCase;

/**
 * Organization management through the console's real middleware (sign-in token, session
 * organization, IAM), on an in-memory SQLite database with the columns of database.mmd that it
 * touches. An admin, signed in to the organization "Head office", makes the requests.
 */
abstract class OrganizationTestCase extends TestCase
{
    private const TABLES = [
        'companies'              => ['stripe_customer_id', 'stripe_connect_id', 'owner_uuid', 'logo_uuid', 'backdrop_uuid', 'place_uuid', 'name', 'website_url', 'description', 'options', 'meta', 'phone', 'currency', 'country', 'timezone', 'plan', 'status', 'type', 'slug', 'trial_ends_at', 'onboarding_completed_at', 'onboarding_completed_by_uuid'],
        'users'                  => ['company_uuid', 'avatar_uuid', 'username', 'email', 'phone', 'password', 'name', 'date_of_birth', 'timezone', 'country', 'ip_address', 'last_login', 'slug', 'type', 'status', 'meta', 'options', 'email_verified_at', 'phone_verified_at', 'remember_token'],
        'company_users'          => ['company_uuid', 'user_uuid', 'status', 'external'],
        'invites'                => ['company_uuid', 'created_by_uuid', 'subject_uuid', 'subject_type', 'uri', 'code', 'protocol', 'recipients', 'reason', 'meta', 'expires_at'],
        'activity'               => ['log_name', 'description', 'company_id', 'subject_id', 'subject_type', 'event', 'causer_id', 'causer_type', 'properties', 'batch_uuid'],
        'personal_access_tokens' => ['tokenable_type', 'tokenable_id', 'name', 'token', 'abilities', 'last_used_at', 'expires_at'],
        'settings'               => ['key', 'value'],
        'oauth_identities'       => ['user_uuid', 'provider'],
        'files'                  => ['path', 'bucket', 'disk'],
        'policies'               => ['company_uuid', 'name', 'guard_name', 'service', 'description'],
        'permissions'            => ['name', 'guard_name', 'service', 'description'],
        'model_has_roles'        => ['role_id', 'model_type', 'model_uuid'],
        'model_has_policies'     => ['policy_id', 'model_type', 'model_uuid'],
        'model_has_permissions'  => ['permission_id', 'model_type', 'model_uuid'],
        'role_has_permissions'   => ['permission_id', 'role_id'],
        'api_request_logs'       => ['company_uuid'],
        'webhook_request_logs'   => ['company_uuid'],
    ];

    protected Company $headOffice;

    protected User $admin;

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();

        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('These tests run on SQLite (pdo_sqlite).');
        }

        foreach (['mysql', 'sandbox'] as $name) {
            config(["database.connections.{$name}" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
            DB::purge($name);
        }
        $this->createTables();

        Redis::swap(\Mockery::mock()->shouldIgnoreMissing());
        config(['responsecache.cache_store' => 'array']);
        Notification::fake();
        // What the extensions set up for a new organization, and the webhooks about a changed one.
        Event::fake(['eloquent.created: ' . Company::class, ResourceLifecycleEvent::class, UserCreatedNewCompany::class]);

        $this->role('Administrator');
        $this->headOffice = $this->organization('Head office');
        $this->admin      = $this->person('Ada Admin', ['type' => 'admin'], $this->headOffice);
    }

    private function createTables(): void
    {
        foreach (self::TABLES as $table => $columns) {
            Schema::connection('mysql')->create($table, function (Blueprint $t) use ($columns) {
                $t->increments('id');
                foreach (['uuid', 'public_id', '_key'] as $column) {
                    $t->string($column)->nullable();
                }
                foreach ($columns as $column) {
                    $t->text($column)->nullable();
                }
                foreach (['created_at', 'updated_at', 'deleted_at'] as $column) {
                    $t->timestamp($column)->nullable();
                }
            });
        }

        // Roles are identified by a uuid in `id`.
        Schema::connection('mysql')->create('roles', function (Blueprint $t) {
            $t->string('id')->primary();
            foreach (['company_uuid', 'name', 'guard_name', 'service', 'description'] as $column) {
                $t->string($column)->nullable();
            }
            foreach (['created_at', 'updated_at', 'deleted_at'] as $column) {
                $t->timestamp($column)->nullable();
            }
        });
    }

    protected function organization(string $name, array $values = []): Company
    {
        $uuid = (string) Str::uuid();
        DB::connection('mysql')->table('companies')->insert($values + [
            'uuid'                    => $uuid,
            'public_id'               => 'company_' . Str::slug($name, ''),
            'name'                    => $name,
            'owner_uuid'              => (string) Str::uuid(),
            'onboarding_completed_at' => now()->toDateTimeString(),
            'created_at'              => now()->toDateTimeString(),
            'updated_at'              => now()->toDateTimeString(),
        ]);

        return Company::withTrashed()->where('uuid', $uuid)->firstOrFail();
    }

    /**
     * An account, which is a member of each organization and signed in to the first.
     */
    protected function person(string $name, array $values = [], Company ...$organizations): User
    {
        $uuid = (string) Str::uuid();
        DB::connection('mysql')->table('users')->insert($values + [
            'uuid'         => $uuid,
            'public_id'    => 'user_' . Str::slug($name, ''),
            'company_uuid' => isset($organizations[0]) ? $organizations[0]->uuid : null,
            'name'         => $name,
            'email'        => Str::slug($name, '.') . '@example.com',
            'type'         => 'user',
            'status'       => 'active',
            'created_at'   => now()->toDateTimeString(),
            'updated_at'   => now()->toDateTimeString(),
        ]);

        $user = User::withTrashed()->where('uuid', $uuid)->firstOrFail();
        foreach ($organizations as $organization) {
            $this->membership($user, $organization);
        }

        return $user;
    }

    protected function membership(User $user, Company $organization, ?string $role = null): CompanyUser
    {
        $member = CompanyUser::create(['company_uuid' => $organization->uuid, 'user_uuid' => $user->uuid, 'status' => 'active']);
        if ($role) {
            DB::connection('mysql')->table('model_has_roles')->insert(['role_id' => $role, 'model_type' => CompanyUser::class, 'model_uuid' => $member->uuid]);
        }

        return $member;
    }

    protected function role(string $name, ?Company $organization = null): string
    {
        $id = (string) Str::uuid();
        DB::connection('mysql')->table('roles')->insert(['id' => $id, 'name' => $name, 'guard_name' => 'sanctum', 'company_uuid' => $organization?->uuid, 'created_at' => now()->toDateTimeString()]);

        return $id;
    }

    /**
     * The role a person has in an organization.
     */
    protected function roleOf(User $user, Company $organization): ?string
    {
        return DB::connection('mysql')->table('company_users')
            ->join('model_has_roles', 'model_has_roles.model_uuid', '=', 'company_users.uuid')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('company_users.user_uuid', $user->uuid)
            ->where('company_users.company_uuid', $organization->uuid)
            ->whereNull('company_users.deleted_at')
            ->value('roles.name');
    }

    /**
     * What an admin did to an organization, oldest first.
     */
    protected function activityOf(Company $organization): array
    {
        return DB::connection('mysql')->table('activity')->where('company_id', $organization->uuid)->orderBy('id')->pluck('description')->all();
    }

    protected function requestAs(?User $user, string $method, string $path, array $data = []): TestResponse
    {
        // The app outlives a request in a test, and its guards keep the last user.
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        if ($user) {
            $this->tokens[$user->uuid] ??= $user->createToken('test')->plainTextToken;
            $this->withToken($this->tokens[$user->uuid]);
        }

        return $this->json($method, '/int/v1/' . $path, $data);
    }

    protected function admin(string $method, string $path, array $data = []): TestResponse
    {
        return $this->requestAs($this->admin, $method, 'admin/organizations' . $path, $data);
    }

    protected function assertRefused(string $message, TestResponse $response, int $status = 422): void
    {
        $this->assertSame([$status, $message], [$response->getStatusCode(), $response->json('errors.0')], (string) $response->getContent());
    }
}
