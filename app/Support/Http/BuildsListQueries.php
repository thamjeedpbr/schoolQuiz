<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Http\Request;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/**
 * Turns a model's `$filterable` declaration into a filtered, sorted, eager-loaded
 * query.
 *
 * The declaration lives on the model rather than in each controller, so the same
 * list behaves the same way wherever it is served, and a filter nobody declared is
 * REJECTED rather than quietly ignored - a client asking for `?district_id=` on an
 * endpoint that does not support it should find out, not receive every row.
 *
 *   protected array $filterable = [
 *       'filters'      => ['district_id', 'scope:search', 'partial:name_en'],
 *       'sorts'        => ['name_en', 'code'],
 *       'includes'     => ['district', 'subDistrict'],
 *       'default_sort' => 'name_en',
 *   ];
 *
 * Both query-string shapes work: `?district_id=3` as well as
 * `?filter[district_id]=3`. The flat form is what a mobile client naturally
 * writes, and it is what the published API already documents; the bracketed form
 * is the package's own and comes free with sorting and includes.
 */
trait BuildsListQueries
{
    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  EloquentBuilder<TModel>  $base
     * @return QueryBuilder<TModel>
     */
    protected function filtered(EloquentBuilder $base, Request $request): QueryBuilder
    {
        $model = $base->getModel();

        // Models outside the BaseModel hierarchy simply declare nothing, and get a
        // plain query rather than an error.
        $declared = method_exists($model, 'filterable')
            ? $model->filterable()
            : ['filters' => [], 'sorts' => [], 'includes' => [], 'default_sort' => null];

        $query = QueryBuilder::for($base, $this->withFlatFilters($request, $declared['filters']))
            ->allowedFilters(...$this->filters($declared['filters']))
            ->allowedSorts(...$declared['sorts'])
            ->allowedIncludes(...$declared['includes']);

        return $declared['default_sort'] === null
            ? $query
            : $query->defaultSort($declared['default_sort']);
    }

    /**
     * Fold `?name=value` into `filter[name]=value` for every declared filter, so
     * the flat form the API documents keeps working. An explicit `filter[...]`
     * wins, because it is the more specific request.
     *
     * @param  list<string>  $specs
     */
    private function withFlatFilters(Request $request, array $specs): Request
    {
        $flat = [];

        foreach ($specs as $spec) {
            $name = $this->nameOf($spec);
            $value = $request->input($name);

            if ($value !== null && $value !== '') {
                $flat[$name] = $value;
            }
        }

        // A copy: the incoming request belongs to the rest of the pipeline.
        $scoped = Request::createFrom($request);
        $scoped->merge(['filter' => [...$flat, ...(array) $request->input('filter', [])]]);

        return $scoped;
    }

    /**
     * @param  list<string>  $specs
     * @return list<AllowedFilter>
     */
    private function filters(array $specs): array
    {
        return array_map(static function (string $spec): AllowedFilter {
            [$kind, $name] = str_contains($spec, ':')
                ? explode(':', $spec, 2)
                : ['exact', $spec];

            return match ($kind) {
                // A model scope - how `search` reaches School::scopeSearch().
                'scope' => AllowedFilter::scope($name),
                'partial' => AllowedFilter::partial($name),
                'trashed' => AllowedFilter::trashed(),
                default => AllowedFilter::exact($name),
            };
        }, $specs);
    }

    private function nameOf(string $spec): string
    {
        return str_contains($spec, ':') ? explode(':', $spec, 2)[1] : $spec;
    }
}
