<?php

declare(strict_types=1);

namespace App\Services\Reports;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Builder;

/**
 * How many questions the bank holds, cut every way it is tagged.
 *
 * Read straight from `questions` - it is one row per question and small next
 * to the answer tables, so a GROUP BY on it is cheap and always current.
 *
 * Filters narrow everything. Each breakdown is a facet: it applies every filter
 * *except its own*, so after picking a level the level table still lists every
 * level (the chosen one marked) and the subject table shows the subjects inside
 * that level. That is what lets an editor drill level -> subject -> class
 * without losing the way back.
 *
 * Archived questions are left out unless the status filter asks for them: they
 * are retired content, and counting them makes the bank look bigger than what an
 * editor can work with. "Live" is exactly `Question::scopeServable` - published
 * and verified - the number a student can actually be served.
 *
 * NULL is a real value on several of these columns (no class = any class, no
 * medium = both, no level = every level). It is filtered and linked as `none`.
 */
final class QuestionBankCounts
{
    /** Filter value standing for "the column is NULL". */
    public const NONE = 'none';

    /** Every dimension the bank can be counted by, in the order the screen shows them. */
    public const DIMENSIONS = [
        'level_id' => 'Level',
        'subject_id' => 'Subject',
        'grade_id' => 'Class',
        'exam_category_id' => 'Exam category',
        'medium' => 'Medium',
        'difficulty' => 'Difficulty',
        'type' => 'Type',
        'status' => 'Status',
    ];

    /** Columns that may be NULL, and what NULL means on each. */
    private const NULL_LABELS = [
        'level_id' => 'No level (every level)',
        'grade_id' => 'No class (every class)',
        'exam_category_id' => 'No exam category',
        'medium' => 'No language (both)',
    ];

    /** @var array<string, string> */
    private array $labelCache = [];

    /**
     * Whether only one exam category's questions are counted, and which (null
     * meaning the default category, as everywhere else).
     */
    private bool $scoped = false;

    private ?int $examCategoryId = null;

    /** @param array<string, string> $filters dimension => value, already validated */
    private function __construct(private readonly array $filters) {}

    /** Counts one exam category's bank only - the admin panel's working category. */
    public function inExamCategory(?int $examCategoryId): self
    {
        $copy = clone $this;
        $copy->scoped = true;
        $copy->examCategoryId = $examCategoryId;
        $copy->labelCache = [];

        return $copy;
    }

    /**
     * Keeps only known dimensions with a usable value; anything else in the
     * query string is ignored rather than trusted.
     *
     * @param array<string, mixed> $input
     */
    public static function fromInput(array $input): self
    {
        $filters = [];

        foreach (array_keys(self::DIMENSIONS) as $dimension) {
            $value = $input[$dimension] ?? null;

            if (! is_scalar($value) || (string) $value === '') {
                continue;
            }

            $value = (string) $value;

            if ($value === self::NONE) {
                if (isset(self::NULL_LABELS[$dimension])) {
                    $filters[$dimension] = $value;
                }

                continue;
            }

            if (self::isValid($dimension, $value)) {
                $filters[$dimension] = $value;
            }
        }

        return new self($filters);
    }

    /** @return array<string, string> */
    public function filters(): array
    {
        return $this->filters;
    }

    /**
     * The headline numbers for the current selection.
     *
     * @return array{total: int, live: int, unverified: int, draft: int, inactive: int, archived: int}
     */
    public function summary(): array
    {
        $row = $this->query()
            ->toBase()
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw($this->liveSql().' AS live')
            ->selectRaw('SUM(CASE WHEN verified_at IS NULL THEN 1 ELSE 0 END) AS unverified')
            ->selectRaw("SUM(CASE WHEN status = 'draft' THEN 1 ELSE 0 END) AS draft")
            ->selectRaw("SUM(CASE WHEN status = 'inactive' THEN 1 ELSE 0 END) AS inactive")
            ->first();

        // Counted on its own: the selection hides archived rows unless asked.
        $archived = $this->query(except: 'status')
            ->where('status', ContentStatus::Archived)
            ->count();

        return [
            'total' => (int) ($row->total ?? 0),
            'live' => (int) ($row->live ?? 0),
            'unverified' => (int) ($row->unverified ?? 0),
            'draft' => (int) ($row->draft ?? 0),
            'inactive' => (int) ($row->inactive ?? 0),
            'archived' => $archived,
        ];
    }

    /**
     * Counts for one dimension, ignoring that dimension's own filter.
     *
     * @return list<array{value: string, label: string, total: int, live: int, selected: bool}>
     */
    public function breakdown(string $dimension): array
    {
        $rows = $this->query(except: $dimension)
            ->toBase()
            ->select($dimension)
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw($this->liveSql().' AS live')
            ->groupBy($dimension)
            ->get();

        $selected = $this->filters[$dimension] ?? null;
        $result = [];

        foreach ($rows as $row) {
            $value = $row->{$dimension} === null ? self::NONE : (string) $row->{$dimension};

            $result[] = [
                'value' => $value,
                'label' => $this->label($dimension, $value),
                'total' => (int) $row->total,
                'live' => (int) $row->live,
                'selected' => $selected === $value,
            ];
        }

        $order = $this->sortOrder($dimension);

        usort($result, static function (array $a, array $b) use ($order): int {
            // NULL ("every class", "both languages") last; then the dimension's
            // natural order, so Class 2 comes before Class 10.
            return [$a['value'] === self::NONE, $order[$a['value']] ?? PHP_INT_MAX, $a['label']]
                <=> [$b['value'] === self::NONE, $order[$b['value']] ?? PHP_INT_MAX, $b['label']];
        });

        return $result;
    }

    /**
     * A two-way grid - subjects down, classes across by default - with every
     * filter applied. Cells hold the total and the live count.
     *
     * @return array{
     *     rows: list<array{value: string, label: string}>,
     *     columns: list<array{value: string, label: string}>,
     *     cells: array<string, array<string, array{total: int, live: int}>>,
     *     rowTotals: array<string, array{total: int, live: int}>,
     *     columnTotals: array<string, array{total: int, live: int}>
     * }
     */
    public function matrix(string $rowDimension = 'subject_id', string $columnDimension = 'grade_id'): array
    {
        $data = $this->query()
            ->toBase()
            ->select([$rowDimension, $columnDimension])
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw($this->liveSql().' AS live')
            ->groupBy($rowDimension, $columnDimension)
            ->get();

        $cells = [];
        $rowTotals = [];
        $columnTotals = [];

        foreach ($data as $item) {
            $r = $item->{$rowDimension} === null ? self::NONE : (string) $item->{$rowDimension};
            $c = $item->{$columnDimension} === null ? self::NONE : (string) $item->{$columnDimension};
            $total = (int) $item->total;
            $live = (int) $item->live;

            $cells[$r][$c] = ['total' => $total, 'live' => $live];
            $rowTotals[$r] = ['total' => ($rowTotals[$r]['total'] ?? 0) + $total, 'live' => ($rowTotals[$r]['live'] ?? 0) + $live];
            $columnTotals[$c] = ['total' => ($columnTotals[$c]['total'] ?? 0) + $total, 'live' => ($columnTotals[$c]['live'] ?? 0) + $live];
        }

        return [
            'rows' => $this->axis($rowDimension, array_keys($rowTotals)),
            'columns' => $this->axis($columnDimension, array_keys($columnTotals)),
            'cells' => $cells,
            'rowTotals' => $rowTotals,
            'columnTotals' => $columnTotals,
        ];
    }

    /** Human name for one value of one dimension. */
    public function label(string $dimension, string $value): string
    {
        if ($value === self::NONE) {
            return self::NULL_LABELS[$dimension] ?? 'None';
        }

        return $this->labels($dimension)[$value] ?? "#{$value} (deleted)";
    }

    /**
     * Every possible value of a dimension, for the filter dropdowns.
     *
     * @return array<string, string>
     */
    public function options(string $dimension): array
    {
        $options = $this->labels($dimension);

        if (isset(self::NULL_LABELS[$dimension])) {
            $options[self::NONE] = self::NULL_LABELS[$dimension];
        }

        return $options;
    }

    /**
     * The questions this selection counts, with `$except` left unfiltered.
     *
     * @return Builder<Question>
     */
    private function query(?string $except = null): Builder
    {
        $query = Question::query()
            ->when($this->scoped, fn (Builder $q) => $q->inExamCategory($this->examCategoryId));

        foreach ($this->filters as $dimension => $value) {
            if ($dimension === $except) {
                continue;
            }

            $value === self::NONE
                ? $query->whereNull($dimension)
                : $query->where($dimension, $value);
        }

        if ($except !== 'status' && ! isset($this->filters['status'])) {
            $query->where('status', '!=', ContentStatus::Archived);
        }

        return $query;
    }

    /** Mirrors Question::scopeServable as a conditional count. */
    private function liveSql(): string
    {
        return sprintf(
            "SUM(CASE WHEN status = '%s' AND verified_at IS NOT NULL THEN 1 ELSE 0 END)",
            ContentStatus::Active->value,
        );
    }

    /**
     * @param list<int|string> $values
     *
     * @return list<array{value: string, label: string}>
     */
    private function axis(string $dimension, array $values): array
    {
        $order = $this->sortOrder($dimension);
        $axis = array_map(fn (int|string $v): array => [
            'value' => (string) $v,
            'label' => $this->label($dimension, (string) $v),
        ], $values);

        usort($axis, static fn (array $a, array $b): int => [$a['value'] === self::NONE, $order[$a['value']] ?? PHP_INT_MAX, $a['label']]
            <=> [$b['value'] === self::NONE, $order[$b['value']] ?? PHP_INT_MAX, $b['label']]);

        return $axis;
    }

    /** @return array<string, int> value => position */
    private function sortOrder(string $dimension): array
    {
        return array_flip(array_map('strval', array_keys($this->labels($dimension))));
    }

    /** @return array<string, string> value => label, in display order */
    private function labels(string $dimension): array
    {
        if (isset($this->labelCache[$dimension])) {
            /** @var array<string, string> */
            return $this->labelCache[$dimension];
        }

        $labels = match ($dimension) {
            'level_id' => Level::query()
                ->when($this->scoped, fn (Builder $q) => $q->inExamCategory($this->examCategoryId))
                ->orderBy('level_number')->get()
                ->mapWithKeys(function (Level $l): array {
                    $title = $l->translate('title');

                    return [(string) $l->id => $title === null || $title === ''
                        ? "Level {$l->level_number}"
                        : "Level {$l->level_number} · {$title}"];
                })->all(),
            'subject_id' => Subject::query()
                ->when($this->scoped, fn (Builder $q) => $q->inExamCategory($this->examCategoryId))
                ->ordered()->get()
                ->mapWithKeys(fn (Subject $s): array => [(string) $s->id => (string) $s->translate('name')])->all(),
            'grade_id' => Grade::query()->orderBy('number')->pluck('number', 'id')
                ->mapWithKeys(fn (int|string $n, int|string $id): array => [(string) $id => "Class {$n}"])->all(),
            'exam_category_id' => ExamCategory::query()->ordered()->pluck('code', 'id')
                ->mapWithKeys(fn (string $code, int|string $id): array => [(string) $id => $code])->all(),
            'medium' => Medium::options(),
            'difficulty' => Difficulty::options(),
            'type' => QuestionType::options(),
            'status' => ContentStatus::options(),
            default => [],
        };

        return $this->labelCache[$dimension] = $labels;
    }

    private static function isValid(string $dimension, string $value): bool
    {
        return match ($dimension) {
            'medium' => Medium::tryFrom($value) !== null,
            'difficulty' => Difficulty::tryFrom($value) !== null,
            'type' => QuestionType::tryFrom($value) !== null,
            'status' => ContentStatus::tryFrom($value) !== null,
            default => ctype_digit($value),
        };
    }
}
