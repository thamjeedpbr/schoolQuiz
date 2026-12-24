{{--
    The listing table. Every simple admin screen renders through this, so column
    styling, the empty state, the edit/delete controls and pagination are defined
    once rather than in a dozen views.

    $columns is heading => closure(record) returning a string.

    Pass $model for records AdminPolicy covers: Edit and Delete then show only to
    those who may use them.
--}}
@props([
    'columns',
    'records',
    'routeName',
    'deletable' => true,
    'model' => null,
])

@php
    $manageable = $model === null || auth()->user()?->can('manage-records', $model);

    // Asked for something and found nothing, as against a screen still empty.
    $filtering = collect(request()->query())->except(['page', 'per_page', 'sort'])->filter(fn ($v) => filled($v))->isNotEmpty();

    // What the delete question calls a record, from whichever name it has.
    $nameOf = function ($record): string {
        $raw = $record->getAttributes();
        $name = $raw['name_en'] ?? $raw['name'] ?? $raw['title'] ?? $raw['code'] ?? null;
        $labels = is_string($name) ? json_decode($name, true) : null;

        return (string) (is_array($labels) ? ($labels['en'] ?? $labels['ml'] ?? '') : $name);
    };
@endphp

<div class="card overflow-hidden">
    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="border-b border-slate-200 bg-slate-50 text-left text-slate-600">
            <tr>
                @foreach (array_keys($columns) as $heading)
                    <th scope="col" class="px-4 py-2.5 font-medium">{{ $heading }}</th>
                @endforeach
                @if ($manageable)
                    <th scope="col" class="cell-actions px-4 py-2.5 font-medium">Actions</th>
                @endif
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse ($records as $record)
                <tr class="group hover:bg-slate-50">
                    @foreach ($columns as $render)
                        @php $cell = $render($record); @endphp
                        {{-- Long names wrap, so the columns after them stay on the screen. --}}
                        <td @class([
                            'px-4 py-2.5 align-middle',
                            'font-medium text-slate-900' => $loop->first,
                            'min-w-52 whitespace-normal' => is_string($cell) && mb_strlen($cell) > 32,
                        ])>
                            @if ($cell === 'Yes')
                                <span class="pill bg-emerald-100 text-emerald-800">Yes</span>
                            @elseif ($cell === 'No')
                                <span class="pill bg-slate-200 text-slate-600">No</span>
                            @else
                                {{ $cell }}
                            @endif
                        </td>
                    @endforeach
                    @if ($manageable)
                        @php $recordName = $nameOf($record); @endphp
                        <td class="cell-actions px-3 py-1.5">
                            <a href="{{ route("{$routeName}.edit", $record) }}" class="row-action">Edit<span class="sr-only"> {{ $recordName }}</span></a>

                            @if ($deletable)
                                <form method="POST" action="{{ route("{$routeName}.destroy", $record) }}" class="inline"
                                      data-confirm="Delete {{ $recordName !== '' ? "“{$recordName}”" : 'this' }}? This cannot be undone."
                                      data-confirm-button="Delete">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="row-action row-action-danger">Delete<span class="sr-only"> {{ $recordName }}</span></button>
                                </form>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columns) + ($manageable ? 1 : 0) }}" class="px-4 py-12 text-center text-slate-500">
                        @if ($filtering)
                            <p>Nothing matches these filters.</p>
                            <a href="{{ url()->current() }}" class="btn btn-secondary btn-sm mt-3">Clear filters</a>
                        @else
                            <p>Nothing here yet.</p>
                            @if ($manageable && Route::has("{$routeName}.create"))
                                <a href="{{ route("{$routeName}.create") }}" class="btn btn-primary btn-sm mt-3">Add the first one</a>
                            @endif
                        @endif
                    </td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>
</div>

@if ($records->hasPages())
    <div class="mt-4">{{ $records->links() }}</div>
@endif
