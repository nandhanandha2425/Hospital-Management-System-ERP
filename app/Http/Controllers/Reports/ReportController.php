<?php

namespace App\Http\Controllers\Reports;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Services\Opd\OpdClock;
use App\Services\Reports\DailyReports;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /reports  (reports.payments.view)  The daily reports with date and branch filters.
 * The payments and refunds table needs reports.payments.view (admin, billing); the OPD, admissions and
 * occupancy tables also need reports.view (admin), and are not even sent to anyone else.
 *
 * The route middleware holds the permission and audits the view. The branch filter can only
 * name one of the user's own branches, and the models' branch scope limits every query to
 * those branches anyway, so a hand-edited URL cannot reach another branch's numbers.
 * Bad filter values are shown as messages next to the filters and the default range is used.
 */
class ReportController extends Controller
{
    public function __invoke(Request $request, OpdClock $clock, DailyReports $reports): Response
    {
        $user = $request->user();
        $today = $clock->today();
        $branches = Branch::query()->whereIn('id', $user->branchIds())->orderBy('name')->get(['id', 'name', 'code']);

        $sections = $user->hasPermission('reports.view') ? DailyReports::SECTIONS : ['payments'];

        $defaults = ['from' => CarbonImmutable::parse($today)->subDays(6)->toDateString(), 'to' => $today, 'branch_id' => null];
        $input = $request->only(['from', 'to', 'branch_id']);

        $validator = Validator::make($input, [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => array_values(array_filter(['nullable', 'date_format:Y-m-d', ($input['from'] ?? null) ? 'after_or_equal:from' : null, 'before_or_equal:'.$today])),
            'branch_id' => ['nullable', 'integer', Rule::in($user->branchIds())],
        ], [
            'from.date_format' => 'Enter the start date as a calendar date.',
            'to.date_format' => 'Enter the end date as a calendar date.',
            'to.after_or_equal' => 'The end date cannot be before the start date.',
            'to.before_or_equal' => 'The end date cannot be in the future.',
            'branch_id.in' => 'Choose one of your own branches.',
        ]);

        $errors = $validator->errors()->toArray();
        $filters = $defaults;
        if (! $validator->fails()) {
            $to = $input['to'] ?? $defaults['to'];
            $filters = [
                'from' => $input['from'] ?? CarbonImmutable::parse($to)->subDays(6)->toDateString(),
                'to' => $to,
                'branch_id' => ($input['branch_id'] ?? null) !== null ? (int) $input['branch_id'] : null,
            ];
            if (CarbonImmutable::parse($filters['from'])->diffInDays(CarbonImmutable::parse($filters['to'])) + 1 > DailyReports::MAX_DAYS) {
                $errors['to'] = ['A report can cover at most '.DailyReports::MAX_DAYS.' days. Showing the last '.DailyReports::MAX_DAYS.' days of that range.'];
                $filters['from'] = CarbonImmutable::parse($filters['to'])->subDays(DailyReports::MAX_DAYS - 1)->toDateString();
            }
        }

        return Inertia::render('hms/reports/Reports', [
            'filters' => $filters,
            'filter_errors' => array_map(fn ($messages) => $messages[0], $errors),
            'branches' => $branches->map(fn (Branch $b) => ['id' => (int) $b->id, 'name' => $b->name, 'code' => $b->code])->values(),
            'max_days' => DailyReports::MAX_DAYS,
            'today' => $today,
            'report' => $reports->build($filters['from'], $filters['to'], $filters['branch_id'], $sections),
        ]);
    }
}
