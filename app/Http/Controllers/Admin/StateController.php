<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Http\Controllers\Admin\Concerns\ListsEnrolment;
use App\Models\State;
use App\Models\Student;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * State administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 */
final class StateController extends AdminController
{
    use CrudController, ListsEnrolment {
        ListsEnrolment::listData insteadof CrudController;
    }

    protected function enrolmentColumn(): string
    {
        return 'state_id';
    }

    /** @return Builder<State> */
    protected function query(Request $request): Builder
    {
        $term = trim($request->string('search')->value());

        $query = State::query()
            ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->where('states.name_en', 'like', "%{$term}%")
                ->orWhere('states.name_ml', 'like', "%{$term}%")
                ->orWhere('states.code', $term)))
            ->orderBy('states.name_en');

        return $this->withEnrolment($query, $request);
    }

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

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var State $record */
        return match (true) {
            $record->districts()->exists() => 'This state has districts, and deleting it would delete them all. Untick Active instead.',
            Student::query()->where('state_id', $record->id)->exists() => 'Students are in this state. Untick Active instead.',
            default => null,
        };
    }
}
