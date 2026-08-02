<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Banner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Home-screen banners.
 *
 * The ordinary CRUD screen with one addition: an image upload. store() and
 * update() are written out rather than inherited because the shared trait knows
 * nothing about media, and a banner's illustration has to be attached to the
 * record after it exists.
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

            'order' => ['required', 'integer', 'min:0', 'max:999'],
            'is_active' => ['boolean'],

            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],

            'image' => ['nullable', 'image', 'mimes:jpeg,png,webp,svg', 'max:2048'],
        ];
    }

    /** @return Builder<Banner> */
    protected function query(Request $request): Builder
    {
        return Banner::query()->ordered();
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate($this->rules($request));

        $banner = Banner::query()->create($this->attributes($validated, $request));
        $this->storeImage($request, $banner);

        return $this->done('admin.banners.index', 'Banner created.');
    }

    public function update(Request $request, Banner $banner): RedirectResponse
    {
        $validated = $request->validate($this->rules($request, $banner));

        $banner->update($this->attributes($validated, $request));
        $this->storeImage($request, $banner);

        return $this->done('admin.banners.index', 'Banner updated.');
    }

    /** Removes the illustration and leaves the rest of the banner alone. */
    public function deleteImage(Banner $banner): RedirectResponse
    {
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
    private function storeImage(Request $request, Banner $banner): void
    {
        if ($request->hasFile('image')) {
            $banner->addMediaFromRequest('image')->toMediaCollection(Banner::IMAGE);
        }
    }
}
