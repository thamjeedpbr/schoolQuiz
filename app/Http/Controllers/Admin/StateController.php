<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\State;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * State administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class StateController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return State::class;
    }

    protected function routeName(): string
    {
        return 'admin.states';
    }

    protected function viewPath(): string
    {
        return 'states';
    }

    protected function label(): string
    {
        return 'State';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:10', Rule::unique('states', 'code')->ignore($record)],
            'name_en' => ['required', 'string', 'max:150'],
            'name_ml' => ['nullable', 'string', 'max:150'],
            'is_active' => ['boolean'],
        ];
    }
}
