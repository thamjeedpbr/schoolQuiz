<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Concerns;

use App\Models\ExamCategory;
use App\Support\AdminCategory;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The shape every simple admin screen shares: list, create, store, edit, update,
 * delete.
 *
 * Grades, subjects, topics, exam categories, schools, geography, badges, levels and
 * rewards are all the same screen with different columns, so they are all this one
 * controller with a handful of methods overridden. Only questions and users, which
 * genuinely differ, get bespoke controllers.
 */
trait CrudController
{
    /** @return class-string<Model> */
    abstract protected function model(): string;

    /** Route name prefix, e.g. "admin.subjects". */
    abstract protected function routeName(): string;

    /** Blade view directory under resources/views/admin. */
    abstract protected function viewPath(): string;

    /** Singular label for headings and flash messages. */
    abstract protected function label(): string;

    /** @return array<string, mixed> validation rules for store and update */
    abstract protected function rules(Request $request, ?Model $record = null): array;

    /**
     * Anything the create/edit form needs beyond the record itself - dropdown
     * options, mostly.
     *
     * @return array<string, mixed>
     */
    protected function formData(): array
    {
        return [];
    }

    /**
     * Anything only the listing shows - summary figures and charts. Kept apart
     * from formData() so the create and edit forms never pay for it.
     *
     * @return array<string, mixed>
     */
    protected function indexData(): array
    {
        return [];
    }

    /**
     * The listing query. Screens that offer filters or a custom sort override this
     * and return their own builder - narrowing a parameter would be unsound, so the
     * hook returns a query rather than receiving one.
     *
     * @return Builder<Model>
     */
    protected function query(Request $request): Builder
    {
        return $this->model()::query();
    }

    /** @return list<string> relations to eager-load on the listing */
    protected function listWith(): array
    {
        return [];
    }

    protected function perPage(): int
    {
        return 25;
    }

    /**
     * Anything the listing shows beyond its rows - headline totals over the
     * filtered set, mostly. Given the fully filtered query, before paging.
     *
     * @param  Builder<covariant Model>  $query
     * @return array<string, mixed>
     */
    protected function listData(Builder $query, Request $request): array
    {
        return [];
    }

    /**
     * Map validated input to model attributes. Override where the form and the
     * table do not line up one to one.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        return $validated;
    }

    /**
     * Whether this screen shows one exam category's records - the one the panel is
     * working on (AdminCategory). Its model must use HasExamCategory. Listing,
     * opening, editing and deleting then see only that category's rows, and a new
     * record is filed under it.
     */
    protected function inWorkingCategory(): bool
    {
        return false;
    }

    /**
     * Narrows every query this screen runs - the listing and the record it opens.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    protected function scoped(Builder $query): Builder
    {
        return $this->inWorkingCategory()
            ? ExamCategory::narrow($query, $query->qualifyColumn('exam_category_id'), AdminCategory::id())
            : $query;
    }

    /**
     * The attributes of a record about to be created.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function creating(array $attributes): array
    {
        return $this->inWorkingCategory()
            ? [...$attributes, 'exam_category_id' => AdminCategory::id()]
            : $attributes;
    }

    /** A record of another exam category is not on this screen: 404, as if it did not exist. */
    protected function ensureOnScreen(Model $record): void
    {
        abort_unless($this->scoped($record->newQuery())->whereKey($record->getKey())->exists(), 404);
    }

    public function index(Request $request): View
    {
        // Filters, sorts and includes come from the model's own declaration; a
        // screen that declares none gets the plain listing it had before.
        $query = $this->filtered($this->scoped($this->query($request))->with($this->listWith()), $request);

        return view("admin.{$this->viewPath()}.index", [
            ...$this->listData($query->getEloquentBuilder(), $request),
            'records' => $query->paginate($this->perPage())->withQueryString(),
            'label' => $this->label(),
            'routeName' => $this->routeName(),
            ...$this->formData(),
            ...$this->indexData(),
        ]);
    }

    public function create(): View
    {
        return view("admin.{$this->viewPath()}.form", [
            'record' => new ($this->model()),
            'label' => $this->label(),
            'routeName' => $this->routeName(),
            ...$this->formData(),
        ]);
    }

    /**
     * Validates and writes one record - created when `$record` is null, else
     * changed. The panel form and the AI connector (Services\Mcp\PanelForm) both
     * save through here, so the two cannot drift.
     */
    public function save(Request $request, ?Model $record = null): Model
    {
        $validated = $request->validate($this->rules($request, $record));
        $attributes = $this->withOrder($this->attributes($validated, $request), $record);

        if ($record === null) {
            $record = $this->model()::query()->create($this->creating($attributes));
        } else {
            $record->update($attributes);
        }

        $this->afterSave($record, $request);

        return $record;
    }

    /**
     * A display order left blank: a new record goes last, an existing one keeps
     * its place. The column is never null.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    protected function withOrder(array $attributes, ?Model $record): array
    {
        if (! array_key_exists('order', $attributes) || $attributes['order'] !== null) {
            return $attributes;
        }

        if ($record !== null) {
            unset($attributes['order']);

            return $attributes;
        }

        return [...$attributes, 'order' => (int) $this->scoped($this->model()::query())->max('order') + 1];
    }

    /** What is stored outside the row itself - an uploaded picture. */
    protected function afterSave(Model $record, Request $request): void {}

    public function store(Request $request): RedirectResponse
    {
        $this->save($request);

        return redirect()
            ->route("{$this->routeName()}.index")
            ->with('status', "{$this->label()} created.");
    }

    /**
     * The record the current route acts on.
     *
     * Implicit route-model binding cannot be used here: the concrete class is only
     * known at runtime through model(), and type-hinting the abstract Model makes
     * the container try to instantiate Model itself. So the route key is resolved
     * against the declared model by hand.
     */
    protected function record(Request $request): Model
    {
        $key = collect($request->route()?->parameters() ?? [])->first();

        return $this->scoped($this->model()::query())->findOrFail($key);
    }

    public function edit(Request $request): View
    {
        return view("admin.{$this->viewPath()}.form", [
            'record' => $this->record($request),
            'label' => $this->label(),
            'routeName' => $this->routeName(),
            ...$this->formData(),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $this->save($request, $this->record($request));

        return redirect()
            ->route("{$this->routeName()}.index")
            ->with('status', "{$this->label()} updated.");
    }

    /**
     * Why this record may not be deleted, or null when nothing depends on it.
     *
     * Deleting is for mistakes. Most of these tables cascade - a class or a
     * subject takes every question under it - so a record in use is refused
     * and switched off (Active) instead.
     */
    protected function deletionBlockedBy(Model $record): ?string
    {
        return null;
    }

    public function destroy(Request $request): RedirectResponse
    {
        $record = $this->record($request);
        $reason = $this->deletionBlockedBy($record);

        if ($reason !== null) {
            return redirect()
                ->route("{$this->routeName()}.index")
                ->withErrors(['delete' => $reason]);
        }

        $record->delete();

        return redirect()
            ->route("{$this->routeName()}.index")
            ->with('status', "{$this->label()} deleted.");
    }
}
