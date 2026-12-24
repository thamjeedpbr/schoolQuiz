<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Student;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Class administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class GradeController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Grade::class;
    }

    protected function routeName(): string
    {
        return 'admin.grades';
    }

    protected function viewPath(): string
    {
        return 'grades';
    }

    protected function label(): string
    {
        return 'Class';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'number' => ['required', 'integer', 'min:1', 'max:12', Rule::unique('grades', 'number')->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'is_active' => ['boolean'],
        ];
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var Grade $record */
        return match (true) {
            Question::query()->where('grade_id', $record->id)->exists() => 'This class has questions, and deleting it would delete them all. Untick Active instead.',
            Student::query()->where('grade_id', $record->id)->exists() => 'Students are in this class. Untick Active instead.',
            default => null,
        };
    }
}
