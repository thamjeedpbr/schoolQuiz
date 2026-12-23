<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\Difficulty;
use App\Models\DailyQuiz;
use App\Models\ExamCategory;
use App\Models\Subject;
use App\Services\DailyQuiz\DailyQuizReport;
use App\Support\AdminCategory;
use App\Support\DailyQuizRules;
use App\Support\PeriodKey;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * What the working category's daily quiz is built from, and how many questions
 * that leaves for each class and medium.
 */
final class DailyQuizController extends AdminController
{
    public function index(DailyQuizReport $report): View
    {
        $category = AdminCategory::current();
        abort_if($category === null, 404);

        $rules = DailyQuizRules::forCategory($category->id);

        return $this->view('daily-quiz.index', [
            'category' => $category,
            'rules' => $rules,
            'subjects' => Subject::query()->inExamCategory($category->id)->ordered()->get(),
            'counts' => $report->counts($category, $rules),
            'leftOut' => $report->leftOut($category, $rules),
            'today' => DailyQuiz::query()
                ->whereDate('date', PeriodKey::day())
                ->where('exam_category_id', $category->id)
                ->with('grade')
                ->withCount('questions')
                ->orderBy('grade_key')
                ->orderBy('medium')
                ->get(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $category = ExamCategory::query()->findOrFail(AdminCategory::id());
        $subjectIds = Subject::query()->inExamCategory($category->id)->pluck('id')->all();

        $data = $request->validate([
            'size' => ['required', 'integer', 'min:1', 'max:'.DailyQuizRules::MAX_SIZE],
            'subjects' => ['required', 'array'],
            'subjects.*' => ['integer', Rule::in($subjectIds)],
            'difficulties' => ['required', 'array'],
            'difficulties.*' => [Rule::in(Difficulty::values())],
            'types' => ['required_unless:photo,1', 'array'],
            'types.*' => [Rule::in(DailyQuizRules::typeChoices())],
            'classes' => ['required', Rule::in(array_keys(DailyQuizRules::CLASS_CHOICES))],
            'premium' => ['boolean'],
            'level_pinned' => ['boolean'],
            'group_only' => ['boolean'],
            'photo' => ['boolean'],
        ], [
            'subjects.required' => 'Tick at least one subject.',
            'difficulties.required' => 'Tick at least one difficulty.',
            'types.required_unless' => 'Tick at least one question type.',
        ]);

        $rules = DailyQuizRules::fromArray([
            ...$data,
            'types' => $data['types'] ?? [],
            'excluded_subject_ids' => array_diff($subjectIds, array_map('intval', $data['subjects'])),
        ]);

        $category->update(['daily_quiz_rules' => $rules->toArray()]);

        return $this->done(
            'admin.daily-quiz.index',
            'Saved. Sets already opened today stay as they are; the new rules apply to every set built from now on.',
        );
    }
}
