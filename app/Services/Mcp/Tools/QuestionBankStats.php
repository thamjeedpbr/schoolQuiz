<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use Closure;
use Illuminate\Database\Eloquent\Builder;

final class QuestionBankStats extends Tool
{
    public function name(): string
    {
        return 'question_bank_stats';
    }

    public function title(): string
    {
        return 'Question bank counts';
    }

    public function description(): string
    {
        return 'How many questions the bank holds: by status, verified or not, how many students can actually be served (published AND verified), per exam category, and per class and subject. Pass `exam_category_id` to count one category only. Use it to find gaps ("which class has few maths questions?").';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'subject_id' => ['type' => 'integer', 'description' => 'Count only this subject.'],
            'exam_category_id' => ['type' => 'integer', 'description' => 'Count only this exam category.'],
            'medium' => ['type' => 'string', 'enum' => ['ml', 'en', 'any']],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('viewAny', Question::class);

        // As students are served: an untagged question is the default category's.
        $base = fn () => Question::query()
            ->when(isset($args['exam_category_id']), fn ($q) => ExamCategory::narrow($q, 'questions.exam_category_id', (int) $args['exam_category_id']))
            ->when(isset($args['subject_id']), fn ($q) => $q->where('subject_id', (int) $args['subject_id']))
            ->when(is_string($args['medium'] ?? null), fn ($q) => $args['medium'] === 'any'
                ? $q->whereNull('medium')
                : $q->where('medium', $args['medium']));

        $grades = Grade::query()->get()->keyBy('id');
        $subjects = Subject::query()->get()->keyBy('id');

        return [
            'total' => $base()->count(),
            'by_status' => $base()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all(),
            'verified' => $base()->whereNotNull('verified_at')->count(),
            'unverified' => $base()->whereNull('verified_at')->count(),
            'servable_to_students' => $base()->servable()->count(),
            'by_exam_category' => $this->byCategory($base),
            'by_class_and_subject' => $base()
                ->selectRaw('grade_id, subject_id, count(*) as n')
                ->where('status', '!=', 'archived')
                ->groupBy('grade_id', 'subject_id')
                ->orderBy('grade_id')
                ->get()
                ->map(fn (Question $row): array => [
                    'class' => QuestionPresenter::label($grades->get($row->grade_id), 'name') ?? 'any class',
                    'subject' => QuestionPresenter::label($subjects->get($row->subject_id), 'name'),
                    'subject_id' => $row->subject_id,
                    'questions' => (int) $row->getAttribute('n'),
                ])->all(),
        ];
    }

    /**
     * @param  Closure(): Builder<Question>  $base
     * @return list<array<string, mixed>>
     */
    private function byCategory(Closure $base): array
    {
        $count = function (Builder $query): array {
            $totals = [];

            foreach ($query->toBase()->selectRaw('exam_category_id, count(*) as n')->groupBy('exam_category_id')->get() as $row) {
                $id = (int) ($row->exam_category_id ?? ExamCategory::defaultId());
                $totals[$id] = ($totals[$id] ?? 0) + (int) $row->n;
            }

            return $totals;
        };

        $all = $count($base());
        $servable = $count($base()->servable());

        return array_values(ExamCategory::query()->ordered()->get()
            ->filter(fn (ExamCategory $c): bool => isset($all[$c->id]))
            ->map(fn (ExamCategory $c): array => [
                'exam_category_id' => $c->id,
                'code' => $c->code,
                'questions' => $all[$c->id],
                'servable_to_students' => $servable[$c->id] ?? 0,
            ])->all());
    }
}
