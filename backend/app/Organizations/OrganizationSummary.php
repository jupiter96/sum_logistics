<?php

namespace App\Organizations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use sum_logistics\Models\Company;

/**
 * The figures on the admin's organization overview. Archived organizations only show in their
 * own count.
 */
class OrganizationSummary
{
    public const MONTHS = 12;

    public const RECENT_DAYS = 30;

    /** A trial that ends within this many days needs attention. */
    public const TRIAL_DAYS = 7;

    private const LIST_LENGTH = 6;

    /**
     * @param string $timezone months start at midnight here
     */
    public function build(string $timezone): array
    {
        return [
            'timezone'  => $timezone,
            'totals'    => $this->totals(),
            'growth'    => $this->growth($timezone),
            'countries' => $this->groups('country'),
            'plans'     => $this->groups('plan'),
            'largest'   => $this->largest(),
            'recent'    => $this->recent(),
            'attention' => $this->attention(),
        ];
    }

    public function totals(): array
    {
        $now    = CarbonImmutable::now();
        $active = "(status IS NULL OR status IN ('', 'active'))";
        $counts = [
            'total'              => ['1 = 1', []],
            'active'             => [$active, []],
            'inactive'           => ["status = 'inactive'", []],
            'suspended'          => ["status = 'suspended'", []],
            'other_status'       => ["NOT {$active} AND status NOT IN ('inactive', 'suspended')", []],
            'missing_owner'      => ['owner_uuid IS NULL', []],
            'onboarding'         => ['onboarding_completed_at IS NULL', []],
            'needs_attention'    => ["onboarding_completed_at IS NULL OR owner_uuid IS NULL OR NOT {$active}", []],
            'new'                => ['created_at >= ?', [$now->subDays(self::RECENT_DAYS)]],
            'new_previous'       => ['created_at >= ? AND created_at < ?', [$now->subDays(self::RECENT_DAYS * 2), $now->subDays(self::RECENT_DAYS)]],
            'trials'             => ['trial_ends_at > ?', [$now]],
            'trials_ending_soon' => ['trial_ends_at > ? AND trial_ends_at <= ?', [$now, $now->addDays(self::TRIAL_DAYS)]],
            'trials_ended'       => ['trial_ends_at <= ?', [$now]],
        ];

        return $this->counts($counts) + [
            'archived' => Company::onlyTrashed()->count(),
            'members'  => (int) $this->memberships()->distinct()->count('company_users.user_uuid'),
        ];
    }

    /**
     * Organizations per month, the current month last: how many were created in it, and how many
     * there were at its end.
     */
    private function growth(string $timezone): array
    {
        $first  = CarbonImmutable::now($timezone)->startOfMonth()->subMonths(self::MONTHS - 1);
        $months = collect(range(0, self::MONTHS - 1))->map(fn (int $index) => $first->addMonths($index));
        $counts = ['earlier' => ['created_at < ?', [$this->stored($first)]]];

        foreach ($months as $index => $month) {
            $counts["month_{$index}"] = ['created_at >= ? AND created_at < ?', [$this->stored($month), $this->stored($month->addMonth())]];
        }

        $counts  = $this->counts($counts);
        $created = $months->map(fn ($month, int $index) => $counts["month_{$index}"]);
        $running = $counts['earlier'];

        return [
            'months'  => $months->map(fn (CarbonImmutable $month) => $month->format('Y-m-d'))->all(),
            'created' => $created->all(),
            'total'   => $created->map(function (int $count) use (&$running) {
                return $running += $count;
            })->all(),
        ];
    }

    /**
     * Organizations by a column, the largest groups first and the rest together at the end.
     *
     * @return list<array{value: ?string, count: int, rest?: bool}>
     */
    private function groups(string $column): array
    {
        $groups = Company::query()->toBase()
            ->selectRaw("NULLIF({$column}, '') AS grouped, COUNT(*) AS organizations")
            ->groupBy('grouped')
            ->orderByDesc('organizations')
            ->get()
            ->map(fn ($row) => ['value' => $row->grouped, 'count' => (int) $row->organizations]);

        $rest = $groups->slice(self::LIST_LENGTH)->sum('count');

        return $groups->take(self::LIST_LENGTH)->when($rest > 0, fn ($groups) => $groups->push(['value' => null, 'count' => $rest, 'rest' => true]))->values()->all();
    }

    private function largest(): array
    {
        return $this->memberships()
            ->groupBy('companies.uuid', 'companies.public_id', 'companies.name')
            ->selectRaw('companies.public_id, companies.name, COUNT(DISTINCT company_users.user_uuid) AS members')
            ->orderByDesc('members')
            ->orderBy('companies.name')
            ->limit(self::LIST_LENGTH)
            ->get()
            ->map(fn ($row) => ['public_id' => $row->public_id, 'name' => $row->name, 'members' => (int) $row->members])
            ->all();
    }

    private function recent(): array
    {
        return Company::with('owner')->latest()->latest('id')->limit(self::LIST_LENGTH)->get()
            ->map(fn (Company $company) => $this->row($company) + ['owner' => $company->owner?->name, 'created_at' => $company->created_at])
            ->all();
    }

    /**
     * Organizations an admin should look at, with why.
     */
    private function attention(): array
    {
        $soon = CarbonImmutable::now()->addDays(self::TRIAL_DAYS);

        return Company::query()
            ->where(fn ($query) => $query
                ->whereNull('owner_uuid')
                ->orWhereNull('onboarding_completed_at')
                ->orWhere(fn ($query) => $query->whereNotNull('status')->whereNotIn('status', ['', 'active']))
                ->orWhere('trial_ends_at', '<=', $soon))
            ->latest()
            ->latest('id')
            ->limit(self::LIST_LENGTH)
            ->get()
            ->map(fn (Company $company) => $this->row($company) + ['reasons' => $this->reasons($company, $soon)])
            ->all();
    }

    /**
     * @return list<string>
     */
    private function reasons(Company $company, CarbonImmutable $soon): array
    {
        $trialEnd = $company->trial_ends_at;

        return array_keys(array_filter([
            'missing_owner' => !$company->owner_uuid,
            'status'        => !in_array($company->status, [null, '', 'active'], true),
            'trial_ended'   => $trialEnd && $trialEnd->isPast(),
            'trial_ending'  => $trialEnd && !$trialEnd->isPast() && $trialEnd->lessThanOrEqualTo($soon),
            'onboarding'    => !$company->onboarding_completed_at,
        ]));
    }

    private function row(Company $company): array
    {
        return ['public_id' => $company->public_id, 'name' => $company->name, 'status' => $company->status ?: 'active'];
    }

    /**
     * Several counts of organizations in one query.
     *
     * @param array<string, array{0: string, 1: array}> $counts name => [SQL condition, bindings]
     *
     * @return array<string, int>
     */
    private function counts(array $counts): array
    {
        $query = Company::query()->toBase();
        foreach ($counts as $name => [$condition, $bindings]) {
            $query->selectRaw("COUNT(CASE WHEN {$condition} THEN 1 END) AS {$name}", array_map(fn ($binding) => $binding->format('Y-m-d H:i:s'), $bindings));
        }

        return array_map('intval', (array) $query->first());
    }

    /**
     * Memberships of people who still exist, in organizations that are not archived.
     */
    private function memberships()
    {
        return DB::connection((new Company())->getConnectionName())
            ->table('company_users')
            ->join('companies', 'companies.uuid', '=', 'company_users.company_uuid')
            ->join('users', 'users.uuid', '=', 'company_users.user_uuid')
            ->whereNull('company_users.deleted_at')
            ->whereNull('companies.deleted_at')
            ->whereNull('users.deleted_at');
    }

    /**
     * A moment as the database stores it.
     */
    private function stored(CarbonImmutable $moment): CarbonImmutable
    {
        return $moment->setTimezone(config('app.timezone', 'UTC'));
    }
}
