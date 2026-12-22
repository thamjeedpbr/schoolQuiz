<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Http\Controllers\Admin\Concerns\ListsEnrolment;
use App\Models\District;
use App\Models\SubDistrict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/**
 * Sub district administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class SubDistrictController extends AdminController
{
    use CrudController, ListsEnrolment {
        ListsEnrolment::listData insteadof CrudController;
    }

    protected function enrolmentColumn(): string
    {
        return 'sub_district_id';
    }

    /** @return Builder<SubDistrict> */
    protected function query(Request $request): Builder
    {
        $term = trim($request->string('search')->value());

        $query = SubDistrict::query()
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('sub_districts.name_en', 'like', "%{$term}%")
                ->orWhere('sub_districts.name_ml', 'like', "%{$term}%")
                ->orWhere('sub_districts.code', $term)))
            ->when($request->integer('district_id'), fn (Builder $q, int $id) => $q->where('sub_districts.district_id', $id))
            ->orderBy('sub_districts.name_en');

        return $this->withEnrolment($query, $request);
    }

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
