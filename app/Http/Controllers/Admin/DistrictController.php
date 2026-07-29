<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\District;
use App\Models\State;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * District administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class DistrictController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return District::class;
    }

    protected function routeName(): string
    {
        return 'admin.districts';
    }

    protected function viewPath(): string
    {
        return 'districts';
    }

    protected function label(): string
    {
        return 'District';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'state_id' => ['required', 'integer', 'exists:states,id'],
            'code' => ['required', 'string', 'max:20'],
            'name_en' => ['required', 'string', 'max:150'],
            'name_ml' => ['nullable', 'string', 'max:150'],
            'is_active' => ['boolean'],
        ];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'states' => State::query()->active()->orderBy('name_en')->pluck('name_en', 'id')->all(),
        ];
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['state'];
    }
}
