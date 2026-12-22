{{--
    The exam category a record belongs to, fixed on its form: a new record goes
    into the category the panel is working on, an existing one keeps its own.
    Every subject, topic, level and set offered beside it is that category's, so
    choosing a different one here would only produce a refused save. Moving a
    record between categories is switching the panel to the other category.
--}}
@props(['category'])

<div>
    <input type="hidden" name="exam_category_id" value="{{ $category?->id }}">
    <p class="block text-sm font-medium text-slate-700">Exam category</p>
    <p class="mt-1 text-sm text-slate-900">
        <span class="rounded bg-slate-100 px-2 py-1 font-semibold">{{ $category?->code ?? '—' }}</span>
    </p>
    <p class="mt-1 text-xs text-slate-500">Students of this category only. Change it with “Working on” in the sidebar.</p>
</div>
