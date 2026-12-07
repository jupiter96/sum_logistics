<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesReaderTimezone;
use App\Statistics\DashboardStatistics;
use App\Statistics\StatisticsAccess;
use App\Statistics\StatisticsPeriod;
use App\Statistics\StatisticsQueries;
use App\Statistics\StatisticsRecords;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * The statistics on the console dashboard: orders, payments, invoices and members of the
 * signed-in user's company.
 *
 *     GET int/v1/dashboard/statistics               the figures of every section the user may see
 *     GET int/v1/dashboard/statistics/{section}     a page of that section's records
 *
 * Query: ?start=&end= (Y-m-d, both or neither; the last 30 days by default, at most 366),
 * ?timezone= (the days are the reader's; see ResolvesReaderTimezone), and for records ?status=
 * (a status group of the section), ?page=, ?per_page=.
 *
 * Console only. Each section needs the permission that lists its records (StatisticsAccess);
 * a summary leaves out the sections the user may not see, and their records answer 403.
 *
 * Routes: App\Providers\RouteServiceProvider::mapDashboardStatisticsRoutes().
 */
class DashboardStatisticsController extends Controller
{
    use ResolvesReaderTimezone;

    public const SECTIONS = ['orders', 'payments', 'invoices', 'users'];

    public function summary(Request $request, StatisticsAccess $access, DashboardStatistics $statistics): JsonResponse
    {
        $error = $this->invalid($request);
        if ($error) {
            return $error;
        }

        $company = session('company');
        if (!$company) {
            return response()->error('No organization is selected.', 400);
        }

        return response()->json($statistics->summary($company, $this->period($request), $access->sectionsFor($request->user())));
    }

    public function records(Request $request, StatisticsAccess $access, StatisticsRecords $records, string $section): JsonResponse
    {
        $error = $this->invalid($request, [
            'status'   => ['nullable', 'string', Rule::in(array_keys(StatisticsQueries::STATUSES[$section]))],
            'page'     => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:' . StatisticsRecords::MAX_PER_PAGE],
        ]);
        if ($error) {
            return $error;
        }

        if (!$access->allows($request->user(), $section)) {
            return response()->error('You do not have permission to view these records.', 403);
        }

        $company = session('company');
        if (!$company) {
            return response()->error('No organization is selected.', 400);
        }

        return response()->json($records->page(
            $section,
            $company,
            $this->period($request),
            $request->query('status') ?: null,
            (int) $request->query('page', 1),
            (int) $request->query('per_page', StatisticsRecords::PER_PAGE),
        ));
    }

    private function period(Request $request): StatisticsPeriod
    {
        return StatisticsPeriod::fromDates($request->query('start'), $request->query('end'), $this->timezone($request));
    }

    /**
     * The first problem with the query, as the console's error response, or null.
     */
    private function invalid(Request $request, array $rules = []): ?JsonResponse
    {
        $validator = Validator::make($request->query(), $rules + [
            'start' => ['nullable', 'required_with:end', 'date_format:Y-m-d'],
            'end'   => ['nullable', 'required_with:start', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $validator->after(function ($validator) use ($request) {
            $start = $request->query('start');
            $end   = $request->query('end');
            if (is_string($start) && is_string($end) && !$validator->errors()->hasAny(['start', 'end'])) {
                $days = (new \DateTimeImmutable($start))->diff(new \DateTimeImmutable($end))->days + 1;
                if ($days > StatisticsPeriod::MAX_DAYS) {
                    $validator->errors()->add('end', 'The period can be at most ' . StatisticsPeriod::MAX_DAYS . ' days.');
                }
            }
        });

        return $validator->fails() ? response()->error($validator->errors()->first(), 422) : null;
    }
}
