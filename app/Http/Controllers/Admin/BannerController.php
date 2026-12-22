<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BannerLayout;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Banner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Home-screen banners.
 *
 * The ordinary CRUD screen with one addition: an image upload, attached in
 * afterSave() because the record has to exist first.
 */
final class BannerController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Banner::class;
    }

    protected function routeName(): string
    {
        return 'admin.banners';
    }

    protected function viewPath(): string
    {
        return 'banners';
    }

    protected function label(): string
    {
        return 'Banner';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'tag' => ['nullable', 'array'],
            'tag.ml' => ['nullable', 'string', 'max:40'],
            'tag.en' => ['nullable', 'string', 'max:40'],

            'title' => ['required', 'array'],
            'title.ml' => ['nullable', 'string', 'max:120'],
            'title.en' => ['nullable', 'string', 'max:120'],

            'subtitle' => ['nullable', 'array'],
            'subtitle.ml' => ['nullable', 'string', 'max:200'],
            'subtitle.en' => ['nullable', 'string', 'max:200'],

            'cta_label' => ['nullable', 'array'],
            'cta_label.ml' => ['nullable', 'string', 'max:30'],
            'cta_label.en' => ['nullable', 'string', 'max:30'],

            // Either somewhere inside the app (/app/play?subject_id=3) or a full
            // external URL. Both are legitimate; the app decides how to open it.
            'link_url' => ['nullable', 'string', 'max:500', 'regex:#^(https?://|/)#'],

            // Two named layouts the app knows how to draw. Not a style field.
            //
            // `sometimes`, not `required`: the form always sends it, and leaving
            // it out means "whatever it already is" - which for a new row is the
            // column default, the house card.
            'layout' => ['sometimes', Rule::enum(BannerLayout::class)],

            'order' => ['required', 'integer', 'min:0', 'max:999'],
            'is_active' => ['boolean'],

            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],

            /*
             * A full-image banner IS its picture, so it cannot be saved without
             * one - a banner that renders as an empty box is worse than a
             * refused form. Already has one? Then this upload is optional and
             * replaces it.
             *
             * The size cap is larger for a full image than for a cut-out: a
             * poster at phone width is a bigger file than a character on a
             * transparent background, and 2 MB refused designed artwork that was
             * perfectly reasonable.
             */
            'image' => [
                $this->needsImage($request, $record) ? 'required' : 'nullable',
                'image',
                'mimes:jpeg,png,webp,svg',
                $this->isFullImage($request) ? 'max:4096' : 'max:2048',
            ],
        ];
    }

    private function isFullImage(Request $request): bool
    {
        return $request->input('layout') === BannerLayout::Image->value;
    }

    /** A full-image banner with nothing already attached must be given one now. */
    private function needsImage(Request $request, ?Model $record): bool
    {
        if (! $this->isFullImage($request)) {
            return false;
        }

        return ! ($record instanceof Banner && $record->imageUrl() !== null);
    }

    /**
     * Extra data every banner form needs - the layout choices.
     *
     * @return array<string, mixed>
     */
    protected function formData(): array
    {
        return [
            'layouts' => collect(BannerLayout::cases())
                ->mapWithKeys(fn (BannerLayout $l): array => [$l->value => $l->label()])
                ->all(),
        ];
    }

    protected function inWorkingCategory(): bool
    {
        return true;
    }

    /** @return Builder<Banner> */
    protected function query(Request $request): Builder
    {
        return Banner::query()->ordered();
    }

    /** Removes the illustration and leaves the rest of the banner alone. */
    public function deleteImage(Banner $banner): RedirectResponse
    {
        $this->ensureOnScreen($banner);
        $banner->clearMediaCollection(Banner::IMAGE);

        return back()->with('status', 'Image removed.');
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        // `image` is a file, not a column.
        unset($validated['image']);

        return $validated;
    }

    /** Single-file collection, so a new upload replaces the old one. */
    protected function afterSave(Model $record, Request $request): void
    {
        $image = $request->file('image');

        if ($record instanceof Banner && $image instanceof UploadedFile) {
            $record->addMedia($image)->toMediaCollection(Banner::IMAGE);
        }
    }
}
