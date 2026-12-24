<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Http\Controllers\Admin\Concerns\ListsEnrolment;
use App\Models\District;
use App\Models\State;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * District administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class DistrictController extends AdminController
{
    use CrudController, ListsEnrolment {
        ListsEnrolment::listData insteadof CrudController;
    }

    protected function enrolmentColumn(): string
    {
        return 'district_id';
    }

    /** @return Builder<District> */
    protected function query(Request $request): Builder
    {
        $term = trim($request->string('search')->value());

        $query = District::query()
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('districts.name_en', 'like', "%{$term}%")
                ->orWhere('districts.name_ml', 'like', "%{$term}%")
                ->orWhere('districts.code', $term)))
            ->when($request->integer('state_id'), fn (Builder $q, int $id) => $q->where('districts.state_id', $id))
            ->orderBy('districts.name_en');

        return $this->withEnrolment($query, $request);
    }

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
            'code' => ['required', 'string', 'max:20', Rule::unique('districts', 'code')
                ->where('state_id', $request->integer('state_id'))
                ->ignore($record)],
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

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var District $record */
        return match (true) {
            $record->subDistricts()->exists() => 'This district has sub districts, and deleting it would delete them all. Untick Active instead.',
            $record->schools()->exists()
                || Student::query()->where('district_id', $record->id)->exists() => 'Schools or students are in this district. Untick Active instead.',
            default => null,
        };
    }
}
