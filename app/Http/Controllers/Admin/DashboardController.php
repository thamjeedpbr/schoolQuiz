<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ContentStatus;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\Student;
use App\Models\SupportTicket;
use App\Support\AdminCategory;
use App\Support\PeriodKey;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

final class DashboardController extends AdminController
{
    private const CHART_DAYS = 14;

    public function __invoke(): View
    {
        // The working category's numbers: its questions, students and answers.
        // Schools are shared by every category, so they are counted whole.
        $category = AdminCategory::id();
        $questions = fn () => Question::query()->inExamCategory($category);
        $answers = fn () => ExamCategory::narrow(QuestionResponse::query(), 'question_responses.exam_category_id', $category);
        $students = fn () => ExamCategory::narrow(Student::query(), 'students.exam_category_id', $category);

        $drafts = $questions()->where('status', ContentStatus::Draft)->count();
        $activity = $this->activity($answers());

        return $this->view('dashboard', [
            'workingCategory' => AdminCategory::current(),
            'stats' => [
                'Questions live' => $questions()->where('status', ContentStatus::Active)->count(),
                'Questions draft' => $drafts,
                'Students' => $students()->count(),
                'Schools' => School::query()->count(),
                'Answers today' => $activity[self::CHART_DAYS - 1]['value'],
                'Answers all time' => $answers()->count(),
            ],
            'statLinks' => [
                'Questions live' => route('admin.questions.index', ['status' => ContentStatus::Active->value]),
                'Questions draft' => route('admin.questions.index', ['status' => ContentStatus::Draft->value]),
                'Students' => route('admin.users.index'),
                'Schools' => route('admin.schools.index'),
                'Answers today' => route('admin.reports.subjects'),
                'Answers all time' => route('admin.reports.question-quality'),
            ],
            'joinedThisWeek' => $students()->where('students.created_at', '>=', now()->subDays(7))->count(),
            'activity' => $activity,

            // Work somebody has to do. A published question nobody has verified is
            // the easy one to miss: it looks live here and no student is served it.
            'todo' => [
                [
                    'count' => SupportTicket::query()->where('unread_by_admin', true)->whereIn('status', ['new', 'in_progress'])->count(),
                    'label' => 'Help desk messages to read',
                    'hint' => 'Families waiting for a reply, in every exam category',
                    'url' => route('admin.support.index'),
                ],
                [
                    'count' => $questions()->where('status', ContentStatus::Active)->whereNull('verified_at')->count(),
                    'label' => 'Published but not verified',
                    'hint' => 'Students are not served these until someone checks them',
                    'url' => route('admin.questions.index', ['status' => ContentStatus::Active->value, 'verified' => 'no']),
                ],
                [
                    'count' => $drafts,
                    'label' => 'Draft questions',
                    'hint' => 'Written, waiting to be published',
                    'url' => route('admin.questions.index', ['status' => ContentStatus::Draft->value]),
                ],
            ],

            // Questions almost everyone gets wrong are usually mis-tagged or have a
            // bad answer key - this is the fastest way to spot them.
            'weakest' => $questions()
                ->with(['subject', 'grade'])
                ->whereRaw('(correct_count + wrong_count) >= 5')
                ->orderByRaw('correct_count / NULLIF(correct_count + wrong_count, 0) ASC')
                ->limit(8)
                ->get(),

            'recentDrafts' => $questions()
                ->with(['subject', 'grade'])
                ->where('status', ContentStatus::Draft)
                ->latest('id')
                ->limit(8)
                ->get(),
        ]);
    }

    /**
     * Answers a day over the last two weeks, today last, quiet days included.
     *
     * @param  Builder<QuestionResponse>  $answers
     * @return list<array{label: string, value: int, title: string}>
     */
    private function activity($answers): array
    {
        $today = Carbon::parse(PeriodKey::day());
        $from = $today->copy()->subDays(self::CHART_DAYS - 1);

        $counts = $answers
            ->where('answered_at', '>=', $from)
            ->selectRaw('DATE(answered_at) AS day, COUNT(*) AS total')
            ->groupByRaw('DATE(answered_at)')
            ->toBase()
            ->pluck('total', 'day');

        $days = [];

        for ($i = 0; $i < self::CHART_DAYS; $i++) {
            $day = $from->copy()->addDays($i);
            $count = (int) ($counts[$day->toDateString()] ?? 0);
            $days[] = [
                'label' => $day->format('j M'),
                'value' => $count,
                'title' => $day->format('D j M').': '.number_format($count).' answers',
            ];
        }

        return $days;
    }
}
