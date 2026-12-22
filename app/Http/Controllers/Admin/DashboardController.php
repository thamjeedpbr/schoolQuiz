<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\ContentStatus;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\Student;
use App\Support\AdminCategory;
use App\Support\PeriodKey;
use Illuminate\Contracts\View\View;

final class DashboardController extends AdminController
{
    public function __invoke(): View
    {
        // The working category's numbers: its questions, students and answers.
        // Schools are shared by every category, so they are counted whole.
        $category = AdminCategory::id();
        $questions = fn () => Question::query()->inExamCategory($category);
        $answers = fn () => ExamCategory::narrow(QuestionResponse::query(), 'question_responses.exam_category_id', $category);

        return $this->view('dashboard', [
            'workingCategory' => AdminCategory::current(),
            'stats' => [
                'Questions live' => $questions()->where('status', ContentStatus::Active)->count(),
                'Questions draft' => $questions()->where('status', ContentStatus::Draft)->count(),
                'Students' => ExamCategory::narrow(Student::query(), 'students.exam_category_id', $category)->count(),
                'Schools' => School::query()->count(),
                'Answers today' => $answers()->whereDate('answered_at', PeriodKey::day())->count(),
                'Answers all time' => $answers()->count(),
            ],

            // Questions almost everyone gets wrong are usually mis-tagged or have a
            // bad answer key - this is the fastest way to spot them.
            'weakest' => $questions()
                ->with(['subject', 'grade'])
                ->whereRaw('(correct_count + wrong_count) >= 5')
                ->orderByRaw('correct_count / NULLIF(correct_count + wrong_count, 0) ASC')
                ->limit(10)
                ->get(),

            'recentDrafts' => $questions()
                ->with(['subject', 'grade'])
                ->where('status', ContentStatus::Draft)
                ->latest('id')
                ->limit(10)
                ->get(),
        ]);
    }
}
