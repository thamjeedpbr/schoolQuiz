<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\SubDistrict;
use App\Models\District;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Sub district administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class SubDistrictController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return SubDistrict::class;
    }

    protected function routeName(): string
    {
        return 'admin.sub-districts';
    }

    protected function viewPath(): string
    {
        return 'sub-districts';
    }

    protected function label(): string
    {
        return 'Sub district';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'district_id' => ['required', 'integer', 'exists:districts,id'],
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
            'districts' => District::query()->active()->orderBy('name_en')->pluck('name_en', 'id')->all(),
        ];
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['district'];
    }
}
