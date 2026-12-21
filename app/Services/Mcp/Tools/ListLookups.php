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
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use Illuminate\Database\Eloquent\Model;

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
        return 'Ids and names of classes (grades), subjects, topics, exam categories (LSS/USS…), XP levels and question groups, plus the allowed values for type, difficulty, medium and status. Use these ids in create_questions / update_question - never invent one. Pass `sections` to fetch only some, and `subject_id` to narrow topics.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'sections' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => self::SECTIONS], 'description' => 'Default: all.'],
            'subject_id' => ['type' => 'integer', 'description' => 'Only topics of this subject.'],
        ]);
    }

    public function handle(array $args, McpContext $context): array
    {
        $sections = is_array($args['sections'] ?? null) && $args['sections'] !== [] ? $args['sections'] : self::SECTIONS;
        $want = fn (string $s): bool => in_array($s, $sections, true);
        $names = fn (Model $m, string $field = 'name'): array => [
            'name_en' => $m->getAttribute($field)['en'] ?? null,
            'name_ml' => $m->getAttribute($field)['ml'] ?? null,
        ];
        $out = [];

        if ($want('grades')) {
            $out['grades'] = Grade::query()->orderBy('number')->get()
                ->map(fn (Grade $g): array => ['id' => $g->id, 'class' => $g->number, ...$names($g), 'active' => $g->is_active, ...QuestionPresenter::stamps($g)])->all();
        }

        if ($want('subjects')) {
            $out['subjects'] = Subject::query()->orderBy('order')->get()
                ->map(fn (Subject $s): array => ['id' => $s->id, 'code' => $s->code, ...$names($s), 'active' => $s->is_active, ...QuestionPresenter::stamps($s)])->all();
        }

        if ($want('topics')) {
            $out['topics'] = Topic::query()
                ->when(isset($args['subject_id']), fn ($q) => $q->where('subject_id', (int) $args['subject_id']))
                ->orderBy('subject_id')->orderBy('order')->get()
                ->map(fn (Topic $t): array => ['id' => $t->id, 'subject_id' => $t->subject_id, 'grade_id' => $t->grade_id, ...$names($t), 'active' => $t->is_active, ...QuestionPresenter::stamps($t)])->all();
        }

        if ($want('exam_categories')) {
            $out['exam_categories'] = ExamCategory::query()->orderBy('order')->get()
                ->map(fn (ExamCategory $c): array => ['id' => $c->id, 'code' => $c->code, ...$names($c), ...QuestionPresenter::stamps($c)])->all();
        }

        if ($want('levels')) {
            $out['levels'] = Level::query()->orderBy('level_number')->get()
                ->map(fn (Level $l): array => ['id' => $l->id, 'level_number' => $l->level_number, 'title' => QuestionPresenter::label($l, 'title'), ...QuestionPresenter::stamps($l)])->all();
        }

        if ($want('question_groups')) {
            $out['question_groups'] = QuestionGroup::query()->orderBy('order')->get()
                ->map(fn (QuestionGroup $g): array => [
                    'id' => $g->id, 'name' => $g->name, 'type' => $g->type->value,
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
