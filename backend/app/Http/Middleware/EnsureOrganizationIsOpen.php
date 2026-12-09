<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use sum_logistics\Models\Company;

/**
 * Keeps members and API keys out of an organization a system admin suspended or archived.
 *
 * core-api stores an organization's status but acts on it nowhere, and an archived (soft
 * deleted) organization would still answer whoever is already signed in to it. Appended to the
 * console and public API groups by RouteServiceProvider, so the organization is already in the
 * session here. Configured in config/organizations.php.
 *
 * In the console, system admins pass, and so does everything needed to sign in or out and to
 * switch to another organization. A public API key acts for its organization whoever made it.
 */
class EnsureOrganizationIsOpen
{
    /** Console paths a member of a closed organization still needs. */
    private const OPEN_PATHS = ['*/v1/auth/*', '*/v1/users/me', '*/v1/users/locale', '*/v1/socket/token', '*/v1/companies/find/*', '*/v1/settings/branding'];

    public function handle(Request $request, \Closure $next, string $surface = 'console')
    {
        $closed = $this->appliesTo($request, $surface) ? $this->closedBecause(session('company')) : null;

        if ($closed) {
            return response()->error($this->message($closed), 403, ['code' => $closed === 'archived' ? 'organization_archived' : 'organization_closed']);
        }

        return $next($request);
    }

    /**
     * What the user is told on the console's pages while their organization is closed to them, or
     * null when it is open.
     */
    public function refusal(Request $request): ?string
    {
        $closed = $this->isEnforced() && !$request->user()?->isAdmin() ? $this->closedBecause(session('company')) : null;

        return $closed ? $this->message($closed) : null;
    }

    private function message(string $closed): string
    {
        return ($closed === 'archived' ? 'This organization has been archived.' : "This organization is {$closed}.") . ' Contact your administrator.';
    }

    private function isEnforced(): bool
    {
        return config('organizations.enforce_access', true) && session('company');
    }

    private function appliesTo(Request $request, string $surface): bool
    {
        if (!$this->isEnforced()) {
            return false;
        }

        if ($surface === 'api') {
            return true;
        }

        return !$request->user()?->isAdmin() && !$request->is(...self::OPEN_PATHS);
    }

    /**
     * 'archived', the status that closes the organization, or null when it is open.
     */
    private function closedBecause(string $uuid): ?string
    {
        $company = Company::withTrashed()->where('uuid', $uuid)->first(['uuid', 'status', 'deleted_at']);

        if ($company?->trashed()) {
            return 'archived';
        }

        return in_array($company?->status, config('organizations.closed_statuses', []), true) ? $company->status : null;
    }
}
