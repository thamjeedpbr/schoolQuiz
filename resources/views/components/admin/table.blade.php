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

@php $manageable = $model === null || auth()->user()?->can('manage-records', $model); @endphp

<div class="bg-white border border-slate-200 rounded shadow-sm overflow-hidden">
    <div class="overflow-x-auto">
        <table class="min-w-full text-sm">
            <thead class="bg-slate-50 text-slate-600 text-left">
            <tr>
                @foreach (array_keys($columns) as $heading)
                    <th class="px-4 py-2.5 font-medium whitespace-nowrap">{{ $heading }}</th>
                @endforeach
                @if ($manageable)
                    <th class="px-4 py-2.5 font-medium text-right">Actions</th>
                @endif
            </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
            @forelse ($records as $record)
                <tr class="hover:bg-slate-50">
                    @foreach ($columns as $render)
                        <td class="px-4 py-2.5 align-top">{{ $render($record) }}</td>
                    @endforeach
                    @if ($manageable)
                        <td class="px-4 py-2.5 text-right whitespace-nowrap">
                            <a href="{{ route("{$routeName}.edit", $record) }}"
                               class="text-slate-700 hover:text-slate-900 underline">Edit</a>

                            @if ($deletable)
                                <form method="POST" action="{{ route("{$routeName}.destroy", $record) }}"
                                      class="inline ml-2"
                                      onsubmit="return confirm('Delete this permanently?')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="text-rose-600 hover:text-rose-800 underline">Delete</button>
                                </form>
                            @endif
                        </td>
                    @endif
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($columns) + ($manageable ? 1 : 0) }}" class="px-4 py-10 text-center text-slate-500">
                        Nothing here yet.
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
