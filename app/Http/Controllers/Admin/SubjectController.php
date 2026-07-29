<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Subject administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class SubjectController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Subject::class;
    }

    protected function routeName(): string
    {
        return 'admin.subjects';
    }

    protected function viewPath(): string
    {
        return 'subjects';
    }

    protected function label(): string
    {
        return 'Subject';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:30', Rule::unique('subjects', 'code')->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }
}
