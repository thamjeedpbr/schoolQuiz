<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\ExamCategory;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use App\Services\Reports\JourneyOverview;
use App\Support\AdminCategory;
use App\Support\AppSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Level administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class LevelController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Level::class;
    }

    protected function routeName(): string
    {
        return 'admin.levels';
    }

    protected function viewPath(): string
    {
        return 'levels';
    }

    protected function label(): string
    {
        return 'Level';
    }

    protected function inWorkingCategory(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            // Each exam category has its own ladder, so a number is unique within one.
            'level_number' => ['required', 'integer', 'min:1', Rule::unique('levels', 'level_number')
                ->where('exam_category_id', $record?->getAttribute('exam_category_id') ?? AdminCategory::id())
                ->ignore($record)],
            // Above every lower level and below every higher one. A mistyped
            // rung would lift children for good: levels are never taken back.
            'xp_required' => ['required', 'integer', 'min:0', self::inOrder($request, $record)],
            'title' => ['required', 'array'],
            'title.ml' => ['required', 'string', 'max:100'],
            'title.en' => ['nullable', 'string', 'max:100'],
        ];
    }

    /** @return Builder<Level> */
    protected function query(Request $request): Builder
    {
        return Level::query()->orderBy('level_number');
    }

    private static function inOrder(Request $request, ?Model $record): \Closure
    {
        return static function (string $attribute, mixed $value, \Closure $fail) use ($request, $record): void {
            $number = $request->integer('level_number');
            $others = Level::query()
                ->inExamCategory($record?->getAttribute('exam_category_id') ?? AdminCategory::id())
                ->when($record !== null, fn (Builder $q) => $q->whereKeyNot($record?->getKey()))
                ->orderBy('level_number')
                ->get();

            $below = $others->where('level_number', '<', $number)->max('xp_required');
            $above = $others->where('level_number', '>', $number)->min('xp_required');

            if ($below !== null && (int) $value <= $below) {
                $fail('This must be more than the level below, which needs '.number_format($below).' XP.');
            }

            if ($above !== null && (int) $value >= $above) {
                $fail('This must be less than the level above, which needs '.number_format($above).' XP. To raise several levels, start from the highest.');
            }
        };
    }

    /**
     * How many servable questions are pinned to each level, for the listing.
     *
     * @return array<string, mixed>
     */
    protected function formData(): array
    {
        return [
            'questionCounts' => app(JourneyOverview::class)->pinnedQuestions(),
            'endlessStep' => AppSettings::levelEndlessStep(),
            'levelsByNumber' => Level::query()->inExamCategory(AdminCategory::id())->orderBy('level_number')->get()->keyBy('level_number'),
        ];
    }

    /**
     * The journey as a whole: where students stand on the ladder and how
     * steep it is.
     *
     * @return array<string, mixed>
     */
    protected function indexData(): array
    {
        return app(JourneyOverview::class)->summary(AdminCategory::id());
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var Level $record */
        return match (true) {
            Question::query()->where('level_id', $record->id)->exists() => 'Questions are pinned to this level, and without it they would be served on every level. Move them first.',
            ExamCategory::narrow(Student::query(), 'students.exam_category_id', $record->exam_category_id)
                ->where('level', $record->level_number)->exists() => 'Students are on this level. Edit it instead.',
            default => null,
        };
    }
}
