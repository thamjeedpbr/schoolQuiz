<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
use App\Services\Mcp\ContentPresenter;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;

/**
 * The ids every write needs. An assistant must never guess a subject id, so the
 * instructions send it here first.
 */
final class ListLookups extends Tool
{
    private const SECTIONS = ['grades', 'subjects', 'topics', 'exam_categories', 'levels', 'question_groups', 'enums'];

    public function name(): string
    {
        return 'list_lookups';
    }

    public function title(): string
    {
        return 'List classes, subjects, topics and other ids';
    }

    public function description(): string
    {
        return 'Ids and names of classes (grades), subjects, topics, exam categories (LSS/USS…), levels and question groups, plus the allowed values for type, difficulty, medium and status. Use these ids in create_questions / update_question - never invent one. Each exam category is a separate track with its own subjects, topics, levels and groups: a question\'s subject, topic, level and group must all carry its own `exam_category_id` (null on a question means the first category, LSS). Pass `exam_category_id` to list one category\'s, `sections` to fetch only some, and `subject_id` to narrow topics.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'sections' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::SECTIONS], 'description' => 'Default: all.'],
            'subject_id' => ['type' => 'integer', 'description' => 'Only topics of this subject.'],
            'exam_category_id' => ['type' => 'integer', 'description' => 'Only this exam category\'s subjects, topics, levels and question groups.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $sections = is_array($args['sections'] ?? null) && $args['sections'] !== [] ? $args['sections'] : self::SECTIONS;
        $want = fn (string $s): bool => in_array($s, $sections, true);
        $out = [];

        // One category's, when asked. Never the admin panel's working category:
        // a connection has no panel session, and asks for what it means.
        $category = isset($args['exam_category_id']) ? (int) $args['exam_category_id'] : null;
        $narrow = fn ($query) => $category === null ? $query : $query->inExamCategory($category);
        $tag = fn (?int $id): array => ['exam_category_id' => $id ?? ExamCategory::defaultId()];

        if ($want('grades')) {
            $out['grades'] = Grade::query()->orderBy('number')->get()
                ->map(ContentPresenter::present(...))->all();
        }

        if ($want('subjects')) {
            $out['subjects'] = $narrow(Subject::query()->with('media'))->orderBy('order')->get()
                ->map(ContentPresenter::present(...))->all();
        }

        if ($want('topics')) {
            $out['topics'] = $narrow(Topic::query())
                ->when(isset($args['subject_id']), fn ($q) => $q->where('subject_id', (int) $args['subject_id']))
                ->orderBy('subject_id')->orderBy('order')->get()
                ->map(ContentPresenter::present(...))->all();
        }

        if ($want('exam_categories')) {
            $out['exam_categories'] = ExamCategory::query()->with('grades')->orderBy('order')->get()
                ->map(ContentPresenter::present(...))->all();
        }

        if ($want('levels')) {
            $out['levels'] = $narrow(Level::query())->orderBy('exam_category_id')->orderBy('level_number')->get()
                ->map(fn (Level $l): array => [...ContentPresenter::present($l), 'title' => QuestionPresenter::label($l, 'title')])->all();
        }

        if ($want('question_groups')) {
            $out['question_groups'] = $narrow(QuestionGroup::query())->orderBy('order')->get()
                ->map(fn (QuestionGroup $g): array => [
                    'id' => $g->id, 'name' => $g->name, 'type' => $g->type->value, ...$tag($g->exam_category_id),
                    'medium' => $g->medium->value, 'active' => $g->is_active,
                    ...QuestionPresenter::stamps($g),
                ])->all();
        }

        if ($want('enums')) {
            $out['enums'] = [
                'type' => array_map(fn (QuestionType $t): array => ['value' => $t->value, 'uses_options' => $t->usesOptions()], QuestionType::cases()),
                'difficulty' => array_column(Difficulty::cases(), 'value'),
                'medium' => ['ml', 'en', 'any'],
                'status' => array_column(ContentStatus::cases(), 'value'),
            ];
        }

        return $out;
    }
}
