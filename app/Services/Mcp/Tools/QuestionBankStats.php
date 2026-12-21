<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;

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
        return 'How many questions the bank holds: by status, verified or not, how many students can actually be served (published AND verified), and per class and subject. Use it to find gaps ("which class has few maths questions?").';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'subject_id' => ['type' => 'integer', 'description' => 'Count only this subject.'],
            'medium' => ['type' => 'string', 'enum' => ['ml', 'en', 'any']],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('viewAny', Question::class);

        $base = fn () => Question::query()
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
            'by_class_and_subject' => $base()
                ->selectRaw('grade_id, subject_id, count(*) as n')
                ->where('status', '!=', 'archived')
                ->groupBy('grade_id', 'subject_id')
                ->orderBy('grade_id')
                ->get()
                ->map(fn (Question $row): array => [
                    'class' => QuestionPresenter::label($grades->get($row->grade_id), 'name') ?? 'any class',
                    'subject' => QuestionPresenter::label($subjects->get($row->subject_id), 'name'),
                    'questions' => (int) $row->getAttribute('n'),
                ])->all(),
        ];
    }
}
