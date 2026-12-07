<?php

namespace App\Statistics;

use sum_logistics\Models\Permission;
use sum_logistics\Models\User;
use sum_logistics\Support\Auth;

/**
 * Which dashboard statistics a user may see.
 *
 * Each section shows records of one IAM resource, so it needs the permission that lists them,
 * decided the way core-api's AuthorizationGuard decides it for that resource's own list
 * endpoint: platform admins see everything; a resource no permission names is open; otherwise
 * the user needs "{service} list {resource}" or a wildcard over it. A user who can open the
 * order list can see the order statistics, and one who cannot open the invoices cannot see
 * their totals here either.
 */
class StatisticsAccess
{
    /**
     * section => [IAM service, IAM resource]
     */
    public const SECTIONS = [
        'orders'   => ['fleet-ops', 'order'],
        'payments' => ['ledger', 'transaction'],
        'invoices' => ['ledger', 'invoice'],
        'users'    => ['iam', 'user'],
    ];

    public function allows(?User $user, string $section): bool
    {
        if (!$user || !isset(self::SECTIONS[$section])) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        [$service, $resource] = self::SECTIONS[$section];
        if (!Auth::isResourceGuarded($resource)) {
            return true;
        }

        $permissions = Permission::findByNames(["{$service} list {$resource}", "{$service} * {$resource}", "{$service} *"]);

        return $permissions->isEmpty() || !$user->doesntHavePermissions($permissions);
    }

    /**
     * @return list<string> the sections the user may see, in SECTIONS order
     */
    public function sectionsFor(?User $user): array
    {
        return array_values(array_filter(array_keys(self::SECTIONS), fn (string $section) => $this->allows($user, $section)));
    }
}
