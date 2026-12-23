<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Models\DailyUserStat;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\School;
use App\Models\Subject;
use App\Services\Reports\LeaderboardReport;
use App\Services\Reports\QuestionBankCounts;
use App\Support\AdminCategory;
use App\Support\PeriodKey;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

/**
 * Reporting.
 *
 * Everything here reads daily_student_stats, the questions table or its cached
 * counters - never question_responses, which grows without bound and is the
 * audit trail rather than a reporting table.
 */
final class ReportController extends AdminController
{
    /**
     * Leaderboards as the admin sees them, for any scope and period. Opens on
     * the state, all time - the board the student app opens on - so the two
     * screens agree until somebody changes a filter.
     */
    public function leaderboards(Request $request, LeaderboardReport $report): View
    {
        $scope = RankScope::tryFrom((string) $request->string('scope')) ?? RankScope::State;
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::AllTime;
        $periodKey = $request->string('period_key')->value() ?: PeriodKey::for($period);
        $subjectId = $request->integer('subject_id');
        // The working category's boards: the ones its students are shown.
        $categoryId = ExamCategory::boardId(AdminCategory::id());

        ['board' => $board, 'scopeId' => $scopeId, 'areas' => $allAreas] = $report->open(
            $scope, $period, $periodKey, $categoryId, $subjectId, $request->integer('scope_id'),
        );

        $entries = (clone $board)
            ->with(['student.grade', 'student.school'])
            ->orderBy('scope_id')
            ->orderBy('rank')
            ->orderBy('student_id')
            ->paginate(50)
            ->withQueryString();

        return $this->view('reports.leaderboards', [
            'entries' => $entries,
            'scope' => $scope,
            'period' => $period,
            'periodKey' => $periodKey,
            'scopeId' => $scopeId,
            'allAreas' => $allAreas,
            ...$report->summary($board, $scope, $period, $subjectId, $categoryId, $scopeId),
            ...$this->filterOptions(),
        ]);
    }

    /** Activity by subject over a period. */
    public function subjects(Request $request): View
    {
        [$from, $to] = $this->range($request);

        $rows = DailyUserStat::query()
            ->select('subject_id')
            ->selectRaw('COUNT(DISTINCT student_id) AS students')
            ->selectRaw('SUM(answered) AS answered, SUM(correct) AS correct, SUM(points) AS points')
            ->where('subject_id', '!=', 0)
            ->whereBetween('stat_date', [$from, $to])
            ->where(fn (Builder $q) => $this->inWorkingCategory($q))
            ->groupBy('subject_id')
            ->orderByDesc('answered')
            ->get();

        $subjects = Subject::query()->get()->keyBy('id');

        return $this->view('reports.subjects', [
            'rows' => $rows,
            'subjects' => $subjects,
            'from' => $from,
            'to' => $to,
            ...$this->filterOptions(),
        ]);
    }

    /** Which schools and districts are actually using the app. */
    public function schools(Request $request): View
    {
        [$from, $to] = $this->range($request);

        $schools = DailyUserStat::query()
            ->select('school_id')
            ->selectRaw('COUNT(DISTINCT student_id) AS students')
            ->selectRaw('SUM(answered) AS answered, SUM(points) AS points')
            ->where('subject_id', 0)
            ->where('school_id', '!=', 0)
            ->whereBetween('stat_date', [$from, $to])
            ->where(fn (Builder $q) => $this->inWorkingCategory($q))
            ->groupBy('school_id')
            ->orderByDesc('points')
            ->limit(50)
            ->get();

        $districts = DailyUserStat::query()
            ->select('district_id')
            ->selectRaw('COUNT(DISTINCT student_id) AS students')
            ->selectRaw('SUM(answered) AS answered, SUM(points) AS points')
            ->where('subject_id', 0)
            ->where('district_id', '!=', 0)
            ->whereBetween('stat_date', [$from, $to])
            ->where(fn (Builder $q) => $this->inWorkingCategory($q))
            ->groupBy('district_id')
            ->orderByDesc('points')
            ->get();

        return $this->view('reports.schools', [
            'schools' => $schools,
            'schoolNames' => School::query()
                ->whereIn('id', $schools->pluck('school_id'))->pluck('name_en', 'id'),
            'districts' => $districts,
            'districtNames' => District::query()->pluck('name_en', 'id'),
            'from' => $from,
            'to' => $to,
            ...$this->filterOptions(),
        ]);
    }

    /**
     * How many questions there are, by level, subject, class, medium and the
     * rest - the whole bank by default, narrowed by whatever is picked.
     */
    public function questionBank(Request $request): View
    {
        $counts = QuestionBankCounts::fromInput($request->query())->inExamCategory(AdminCategory::id());

        $breakdowns = [];
        foreach (QuestionBankCounts::DIMENSIONS as $dimension => $label) {
            $breakdowns[$dimension] = ['label' => $label, 'rows' => $counts->breakdown($dimension)];
        }

        return $this->view('reports.question-bank', [
            'counts' => $counts,
            'filters' => $counts->filters(),
            'summary' => $counts->summary(),
            'breakdowns' => $breakdowns,
            'matrix' => $counts->matrix(),
            'options' => array_map(
                fn (string $dimension): array => $counts->options($dimension),
                array_combine(array_keys(QuestionBankCounts::DIMENSIONS), array_keys(QuestionBankCounts::DIMENSIONS)),
            ),
        ]);
    }

    /**
     * Questions students get wrong most often.
     *
     * A question almost nobody answers correctly is usually mis-tagged as the wrong
     * difficulty, or has a bad answer key - this is the fastest way to find both.
     */
    public function questionQuality(Request $request): View
    {
        $minimum = max(1, $request->integer('minimum', 5));

        $questions = Question::query()
            ->with(['subject', 'grade'])
            ->inExamCategory(AdminCategory::id())
            ->whereRaw('(correct_count + wrong_count) >= ?', [$minimum])
            ->select('*')
            ->selectRaw('ROUND(correct_count / NULLIF(correct_count + wrong_count, 0) * 100, 1) AS success_rate')
            ->orderByRaw('correct_count / NULLIF(correct_count + wrong_count, 0) ASC')
            ->paginate(50)
            ->withQueryString();

        return $this->view('reports.question-quality', [
            'questions' => $questions,
            'minimum' => $minimum,
        ]);
    }

    /** @return array{0: string, 1: string} */
    private function range(Request $request): array
    {
        $period = RankPeriod::tryFrom((string) $request->string('period')) ?? RankPeriod::Monthly;
        [$from, $to] = PeriodKey::range($period);

        return [
            $request->string('from')->value() ?: $from->toDateString(),
            $request->string('to')->value() ?: $to->toDateString(),
        ];
    }

    /** @return array<string, mixed> */
    private function filterOptions(): array
    {
        return [
            'scopes' => RankScope::options(),
            'periods' => RankPeriod::options(),
            'subjectOptions' => Subject::query()->inExamCategory(AdminCategory::id())->active()->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [$s->id => $s->translate('name')])->all(),
        ];
    }

    /**
     * Rollup rows earned in the working category. Rows with no category (0) are
     * the default category's, as on the boards themselves.
     *
     * @param  Builder<DailyUserStat>  $query
     */
    private function inWorkingCategory(Builder $query): void
    {
        $category = ExamCategory::boardId(AdminCategory::id());

        $query->where('exam_category_id', $category)
            ->when($category === ExamCategory::defaultId(), fn (Builder $q) => $q->orWhere('exam_category_id', 0));
    }
}
