<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Level;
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
            'xp_required' => ['required', 'integer', 'min:0'],
            'title' => ['required', 'array'],
            'title.ml' => ['required', 'string', 'max:100'],
            'title.en' => ['nullable', 'string', 'max:100'],
        ];
    }
}
