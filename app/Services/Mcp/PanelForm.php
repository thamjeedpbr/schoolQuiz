<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Enums\BannerLayout;
use App\Http\Controllers\Admin\BadgeController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\ExamCategoryController;
use App\Http\Controllers\Admin\GradeController;
use App\Http\Controllers\Admin\LevelController;
use App\Http\Controllers\Admin\RewardController;
use App\Http\Controllers\Admin\SubjectController;
use App\Http\Controllers\Admin\TopicController;
use App\Models\Badge;
use App\Models\Banner;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Reward;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use App\Policies\AdminPolicy;
use App\Support\AdminCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Fills in one of the panel's simple forms (CrudController) for an assistant:
 * the same rules, the same mapping to columns, the same save. The exam category
 * is the one the call names, never the panel session's.
 */
final class PanelForm
{
    /** The panel's own list of who changes what (AdminPolicy). */
    private const ABILITIES = [
        Grade::class => 'manageTaxonomy',
        Subject::class => 'manageTaxonomy',
        Topic::class => 'manageTaxonomy',
        // These reach every student at once.
        ExamCategory::class => 'manageSystem',
        Banner::class => 'manageSystem',
        Level::class => 'manageSystem',
        Badge::class => 'manageSystem',
        Reward::class => 'manageSystem',
    ];

    /** @param  class-string<Model>  $model */
    public static function allows(User $user, string $model): bool
    {
        $policy = new AdminPolicy;
        $ability = self::ABILITIES[$model] ?? throw new InvalidArgumentException("No panel form for {$model}.");

        return $policy->before($user, $ability)
            ?? ($ability === 'manageTaxonomy' ? $policy->manageTaxonomy($user) : $policy->manageSystem($user));
    }

    /**
     * Creates a record (`$record` null) or changes one.
     *
     * @param  class-string<Model>  $model
     * @param  array<string, mixed>  $input  the whole form, as the panel posts it
     * @param  array<string, UploadedFile>  $files
     * @return array{0: Model, 1: int} the record, and how many students changed exam category
     */
    public function save(string $model, array $input, array $files, ?Model $record, ?int $categoryId): array
    {
        $controller = $this->controller($model);
        $request = Request::create('/', 'POST', $input, files: $files);

        try {
            $saved = DB::transaction(fn (): Model => AdminCategory::using(
                $categoryId,
                fn (): Model => $controller->save($request, $record),
            ));
        } catch (ValidationException $e) {
            throw new ToolError('Validation failed. Fix these fields and try again.', ['errors' => $e->errors()]);
        }

        return [$saved, $controller instanceof ExamCategoryController ? $controller->movedStudents() : 0];
    }

    /** Puts a picture on an existing banner or subject, replacing the one it has. */
    public function setPicture(Banner|Subject $record, UploadedFile $picture): void
    {
        $field = $record instanceof Banner ? 'image' : 'icon_image';

        $this->save($record::class, self::values($record), [$field => $picture], $record, $record->exam_category_id);
        $record->touch();
    }

    /**
     * What the edit form holds for a record before anything is typed. A partial
     * edit starts from this, so a field nobody mentioned keeps its value.
     *
     * @return array<string, mixed>
     */
    public static function values(Model $record): array
    {
        return match (true) {
            $record instanceof Grade => $record->only(['number', 'name', 'is_active']),
            $record instanceof Subject => $record->only(['code', 'name', 'order', 'is_active', 'in_timed_quiz']),
            $record instanceof Topic => $record->only(['subject_id', 'grade_id', 'parent_id', 'name', 'order', 'is_active']),
            $record instanceof ExamCategory => [
                ...$record->only(['code', 'name', 'short_name', 'description', 'order', 'is_active', 'is_published', 'in_timed_quiz', 'uses_grades']),
                'grades' => $record->grades()->pluck('grades.id')->all(),
            ],
            $record instanceof Banner => [
                ...$record->only(['tag', 'title', 'subtitle', 'cta_label', 'link_url', 'order', 'is_active']),
                'layout' => ($record->layout ?? BannerLayout::Card)->value,
                'starts_at' => $record->starts_at?->format('Y-m-d H:i:s'),
                'ends_at' => $record->ends_at?->format('Y-m-d H:i:s'),
            ],
            $record instanceof Level => $record->only(['level_number', 'xp_required', 'title']),
            $record instanceof Badge => [
                ...$record->only(['code', 'name', 'description', 'icon', 'order', 'is_active']),
                'criteria_type' => $record->criteria['type'],
                'criteria_value' => $record->target(),
                'criteria_subject_code' => $record->criteria['subject_code'] ?? null,
                'criteria_after_level' => $record->afterLevel(),
            ],
            $record instanceof Reward => [
                ...$record->only(['day_index', 'name', 'is_active']),
                'type' => $record->type->value,
                'coins' => (int) ($record->payload['coins'] ?? 0),
            ],
            default => throw new InvalidArgumentException('No panel form for '.$record::class.'.'),
        };
    }

    /** @param  class-string<Model>  $model */
    private function controller(string $model): BadgeController|BannerController|ExamCategoryController|GradeController|LevelController|RewardController|SubjectController|TopicController
    {
        return match ($model) {
            Grade::class => app(GradeController::class),
            Subject::class => app(SubjectController::class),
            Topic::class => app(TopicController::class),
            ExamCategory::class => app(ExamCategoryController::class),
            Banner::class => app(BannerController::class),
            Level::class => app(LevelController::class),
            Badge::class => app(BadgeController::class),
            Reward::class => app(RewardController::class),
            default => throw new InvalidArgumentException("No panel form for {$model}."),
        };
    }
}
