<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\District;
use App\Models\School;
use App\Models\SubDistrict;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The school master list. Searchable because it runs to thousands of rows once the
 * official spreadsheet is imported.
 */
final class SchoolController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return School::class;
    }

    protected function routeName(): string
    {
        return 'admin.schools';
    }

    protected function viewPath(): string
    {
        return 'schools';
    }

    protected function label(): string
    {
        return 'School';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'code' => ['required', 'string', 'max:20', Rule::unique('schools', 'code')->ignore($record)],
            'name_en' => ['required', 'string', 'max:255'],
            'name_ml' => ['nullable', 'string', 'max:255'],
            'sub_district_id' => ['nullable', 'integer', 'exists:sub_districts,id'],
            'address_line' => ['nullable', 'string', 'max:255'],
            'place' => ['nullable', 'string', 'max:150'],
            'post_office' => ['nullable', 'string', 'max:150'],
            'pincode' => ['nullable', 'string', 'max:10'],
            'category' => ['nullable', Rule::in(['LP', 'UP', 'HS', 'HSS'])],
            'management' => ['nullable', Rule::in(['govt', 'aided', 'unaided', 'cbse', 'others'])],
            'medium' => ['nullable', 'string', 'max:50'],
            'phone' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'email', 'max:100'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * District and state are copied from the chosen sub-district rather than asked
     * for: that denormalisation is what makes district and state rankings a
     * single-table group-by, and it must never drift from the geography chain.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        $subDistrict = isset($validated['sub_district_id'])
            ? SubDistrict::query()->with('district')->find($validated['sub_district_id'])
            : null;

        $validated['district_id'] = $subDistrict?->district_id;
        $validated['state_id'] = $subDistrict?->district?->state_id;

        return $validated;
    }

    /** @return Builder<School> */
    protected function query(Request $request): Builder
    {
        return School::query()
            ->when($request->filled('search'), fn (Builder $q) => $q->search($request->string('search')->value()))
            ->when($request->integer('district_id'), fn (Builder $q, int $id) => $q->where('district_id', $id))
            ->orderBy('name_en');
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['district', 'subDistrict'];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return [
            'districts' => District::query()->active()->orderBy('name_en')->pluck('name_en', 'id')->all(),
            'subDistricts' => SubDistrict::query()->active()->with('district')->orderBy('name_en')->get()
                ->mapWithKeys(fn (SubDistrict $s): array => [
                    $s->id => "{$s->name_en} ({$s->district?->name_en})",
                ])->all(),
            'categories' => ['LP' => 'LP', 'UP' => 'UP', 'HS' => 'HS', 'HSS' => 'HSS'],
            'managements' => [
                'govt' => 'Government', 'aided' => 'Aided', 'unaided' => 'Unaided',
                'cbse' => 'CBSE', 'others' => 'Others',
            ],
        ];
    }
}
