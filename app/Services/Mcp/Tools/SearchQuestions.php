<?php

declare(strict_types=1);

namespace App\Services\Mcp\Tools;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Services\Mcp\McpContext;
use App\Services\Mcp\QuestionPresenter;
use App\Services\Mcp\ToolError;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

final class SearchQuestions extends Tool
{
    private const EXACT = ['grade_id', 'subject_id', 'topic_id', 'level_id', 'year'];

    public function name(): string
    {
        return 'search_questions';
    }

    public function title(): string
    {
        return 'Search the question bank';
    }

    public function description(): string
    {
        return 'Lists questions (newest first by default; `sort` for oldest or recently updated) with filters: when they were added or last changed (`created_from`/`created_to`, `updated_from`/`updated_to`, whole days in India time), free text (`query`, matched against the question and explanation, Malayalam or English), class, subject, topic, medium, type, difficulty, status, verified, question group. Returns short rows; use get_question for options and the answer key. Use it to check for duplicates before adding questions.';
    }

    public function inputSchema(): array
    {
        return self::schema([
            'query' => ['type' => 'string', 'description' => 'Words from the question or explanation.'],
            'grade_id' => ['type' => 'integer'],
            'subject_id' => ['type' => 'integer'],
            'topic_id' => ['type' => 'integer'],
            'level_id' => ['type' => 'integer'],
            'exam_category_id' => ['type' => 'integer'],
            'question_group_id' => ['type' => 'integer'],
            'year' => ['type' => 'integer'],
            'medium' => ['type' => 'string', 'enum' => ['ml', 'en', 'any']],
            'type' => ['type' => 'string', 'enum' => array_column(QuestionType::cases(), 'value')],
            'difficulty' => ['type' => 'string', 'enum' => array_column(Difficulty::cases(), 'value')],
            'status' => ['type' => 'string', 'enum' => [...array_column(ContentStatus::cases(), 'value'), 'current'], 'description' => '"current" = anything but archived.'],
            'verified' => ['type' => 'boolean'],
            'is_new' => ['type' => 'boolean', 'description' => 'true = only questions that count as new now: served, and first published and verified within the new-question window. They pay extra XP to students who joined before that. false = the rest.'],
            'created_from' => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD, India time. Added on or after this day.'],
            'created_to' => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD. Added on or before this day.'],
            'updated_from' => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD. Last changed on or after this day.'],
            'updated_to' => ['type' => 'string', 'format' => 'date', 'description' => 'YYYY-MM-DD. Last changed on or before this day.'],
            'sort' => ['type' => 'string', 'enum' => ['newest', 'oldest', 'recently_updated'], 'description' => 'Default newest (by id).'],
            'page' => ['type' => 'integer', 'minimum' => 1],
            'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 100, 'description' => 'Default 25.'],
        ]);
    }

    /** @param  array<string, mixed>  $args */
    private function day(array $args, string $key): ?CarbonImmutable
    {
        $value = $args[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            throw new ToolError("`{$key}` must be a date as YYYY-MM-DD.");
        }

        $day = CarbonImmutable::createFromFormat('!Y-m-d', $value, config('app.timezone'));

        if ($day === null || $day->format('Y-m-d') !== $value) {
            throw new ToolError("`{$key}` is not a real date: {$value}.");
        }

        return $day;
    }

    public function handle(array $args, McpContext $context): array
    {
        $context->authorize('viewAny', Question::class);

        $query = Question::query()->with(['grade', 'subject']);

        match ($args['sort'] ?? 'newest') {
            'oldest' => $query->oldest('id'),
            'recently_updated' => $query->latest('updated_at')->latest('id'),
            default => $query->latest('id'),
        };

        // Whole India days: the app and MySQL share the Asia/Kolkata clock
        // (docs/timezone.md), so the day's bounds in PHP are the day in SQL.
        foreach (['created' => 'created_at', 'updated' => 'updated_at'] as $prefix => $column) {
            if (($from = $this->day($args, "{$prefix}_from")) !== null) {
                $query->where("questions.{$column}", '>=', $from->startOfDay());
            }

            if (($to = $this->day($args, "{$prefix}_to")) !== null) {
                $query->where("questions.{$column}", '<=', $to->endOfDay());
            }
        }

        if (is_string($args['query'] ?? null)) {
            $query->search($args['query']);
        }

        foreach (self::EXACT as $column) {
            if (isset($args[$column])) {
                $query->where("questions.{$column}", (int) $args[$column]);
            }
        }

        foreach (['type', 'difficulty'] as $column) {
            if (is_string($args[$column] ?? null)) {
                $query->where($column, $args[$column]);
            }
        }

        if (is_string($args['medium'] ?? null)) {
            $args['medium'] === 'any' ? $query->whereNull('medium') : $query->where('medium', $args['medium']);
        }

        if (is_string($args['status'] ?? null)) {
            $args['status'] === 'current'
                ? $query->where('status', '!=', ContentStatus::Archived)
                : $query->where('status', $args['status']);
        }

        if (isset($args['verified'])) {
            (bool) $args['verified'] ? $query->whereNotNull('verified_at') : $query->whereNull('verified_at');
        }

        // As students are served: an untagged question is the default category's.
        if (isset($args['exam_category_id'])) {
            ExamCategory::narrow($query, 'questions.exam_category_id', (int) $args['exam_category_id']);
        }

        if (isset($args['is_new'])) {
            $new = Question::query()->servable()->where('questions.first_live_at', '>', QuestionPresenter::newSince())->select('questions.id');
            // By id: "not new" must also keep the rows that were never live.
            (bool) $args['is_new'] ? $query->whereIn('questions.id', $new) : $query->whereNotIn('questions.id', $new);
        }

        if (isset($args['question_group_id'])) {
            $query->whereHas('groups', fn (Builder $q) => $q->where('question_groups.id', (int) $args['question_group_id']));
        }

        $perPage = min(100, max(1, (int) ($args['per_page'] ?? 25)));
        $page = $query->paginate($perPage, page: max(1, (int) ($args['page'] ?? 1)));

        return [
            'questions' => array_map(QuestionPresenter::summary(...), $page->items()),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'has_more' => $page->hasMorePages(),
        ];
    }
}
