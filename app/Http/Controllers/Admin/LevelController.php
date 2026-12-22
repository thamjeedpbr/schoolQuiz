<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\RecalculateLevelCurve;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Level;
use App\Services\Reports\JourneyOverview;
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

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'level_number' => ['required', 'integer', 'min:1', Rule::unique('levels', 'level_number')->ignore($record)],
            // The typed value. The effective target is derived from it, and
            // from the question bank for a level switched to auto.
            'points_manual' => ['required', 'integer', 'min:0'],
            'points_auto' => ['boolean'],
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

    /**
     * Pinned-question counts and the points each one is worth, for the listing and
     * the form's explanation of what Auto will do.
     *
     * @return array<string, mixed>
     */
    protected function formData(): array
    {
        return [
            'questionCounts' => app(RecalculateLevelCurve::class)->questionCounts(),
            'pointsPerQuestion' => (int) config('quiz.levels.auto_points_per_question'),
            'levelsByNumber' => Level::query()->orderBy('level_number')->get()->keyBy('level_number'),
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
        return app(JourneyOverview::class)->summary();
    }
}
