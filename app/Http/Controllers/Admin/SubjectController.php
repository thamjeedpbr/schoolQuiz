<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Subject;
use App\Support\AdminCategory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Subject administration. The listing, form and delete behaviour all come from
 * CrudController - only what differs is declared here.
 *
 * The one addition is the icon upload. store() and update() are written out
 * rather than inherited because the trait's versions know nothing about media,
 * and a subject's picture has to be attached after the row exists - the same
 * shape as BannerController, for the same reason.
 */
final class SubjectController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Subject::class;
    }

    protected function routeName(): string
    {
        return 'admin.subjects';
    }

    protected function viewPath(): string
    {
        return 'subjects';
    }

    protected function label(): string
    {
        return 'Subject';
    }

    protected function inWorkingCategory(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            // Unique within the exam category: LSS and USS may both have MATHS.
            'code' => ['required', 'string', 'max:30', Rule::unique('subjects', 'code')
                ->where('exam_category_id', $record?->getAttribute('exam_category_id') ?? AdminCategory::id())
                ->ignore($record)],
            'name' => ['required', 'array'],
            'name.ml' => ['required', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'order' => ['nullable', 'integer', 'min:0'],
            'is_active' => ['boolean'],
            'in_timed_quiz' => ['boolean'],

            /*
             * Optional, always. A subject without a picture is not broken - the
             * app draws its initial in a coloured tile instead, which is a
             * deliberate design rather than a placeholder, so there is nothing
             * to force here.
             *
             * 512 KB is generous for something drawn at 48px and still small
             * enough that nobody uploads a photograph by accident.
             */
            /*
             * 4 MB, not 512 KB. The cap used to be tight enough that a normal
             * export off a design tool - around 1-2 MB at 1250px - was rejected
             * outright, which made uploading an icon a job of resizing it first.
             * The server downscales to 256px WebP on the way in now (see
             * Subject::registerMediaConversions), so the only thing this number
             * still has to do is stop somebody uploading a photograph by
             * accident.
             */
            'icon_image' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp,svg', 'max:4096'],
        ];
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->rules($request));

        $subject = Subject::query()->create($this->creating($this->attributes($validated, $request)));
        $this->storeIcon($request, $subject);

        return redirect()->route('admin.subjects.index')->with('status', 'Subject created.');
    }

    public function update(Request $request, Subject $subject): RedirectResponse
    {
        $this->ensureOnScreen($subject);
        $validated = $request->validate($this->rules($request, $subject));

        $subject->update($this->attributes($validated, $request));
        $this->storeIcon($request, $subject);

        return redirect()->route('admin.subjects.index')->with('status', 'Subject updated.');
    }

    /** Removes the picture and leaves the rest of the subject alone. */
    public function deleteIcon(Subject $subject): RedirectResponse
    {
        $this->ensureOnScreen($subject);
        $subject->clearMediaCollection(Subject::ICON);

        return back()->with('status', 'Icon removed. The subject falls back to its initial.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        // `icon_image` is a file, not a column - `icon` is the column, and it
        // holds a short text mark rather than a picture.
        unset($validated['icon_image']);

        return $validated;
    }

    /** Single-file collection, so a new upload replaces the old one. */
    private function storeIcon(Request $request, Subject $subject): void
    {
        if ($request->hasFile('icon_image')) {
            $subject->addMediaFromRequest('icon_image')->toMediaCollection(Subject::ICON);
        }
    }
}
