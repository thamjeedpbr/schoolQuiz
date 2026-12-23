<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\BannerAnimation;
use App\Enums\BannerLayout;
use App\Enums\PushDestination;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Banner;
use App\Models\QuestionGroup;
use App\Support\AdminCategory;
use App\Support\BannerLink;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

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
        // Fields the chosen link does not use are dropped, not validated: the form
        // hides them, so an error there would be one nobody can see.
        $chosen = $request->has('link_to');
        $linkTo = $request->input('link_to');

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

            // What a tap opens: a screen from the list, or an address typed below.
            // Left out altogether (the AI connector may), link_url stands alone.
            'link_to' => ['sometimes', 'nullable', Rule::in([...BannerLink::keys(), BannerLink::CUSTOM])],
            'question_group_id' => $linkTo === PushDestination::QuestionGroup->value
                ? ['required', 'integer']
                : ['exclude'],

            // Either somewhere inside the app (/app/play?subject_id=3) or a full
            // external URL. Both are legitimate; the app decides how to open it.
            'link_url' => $chosen && $linkTo !== BannerLink::CUSTOM
                ? ['exclude']
                : [$chosen ? 'required' : 'nullable', 'string', 'max:500', 'regex:#^(https?://|/)#'],

            // Two named layouts the app knows how to draw. Not a style field.
            //
            // `sometimes`, not `required`: the form always sends it, and leaving
            // it out means "whatever it already is" - which for a new row is the
            // column default, the house card.
            'layout' => ['sometimes', Rule::enum(BannerLayout::class)],

            'tap_animation' => ['sometimes', 'nullable', Rule::enum(BannerAnimation::class)],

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
            'animations' => collect(BannerAnimation::cases())
                ->mapWithKeys(fn (BannerAnimation $a): array => [$a->value => $a->label()])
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

        if (array_key_exists('link_to', $validated) && $validated['link_to'] !== BannerLink::CUSTOM) {
            $validated['link_url'] = $this->chosenPath($validated, $request);
        }

        // Only the path is stored.
        unset($validated['link_to'], $validated['question_group_id']);

        return $validated;
    }

    /** @param  array<string, mixed>  $validated */
    private function chosenPath(array $validated, Request $request): ?string
    {
        if ($validated['link_to'] === null) {
            return null;
        }

        $groupId = isset($validated['question_group_id']) ? (int) $validated['question_group_id'] : null;
        $path = BannerLink::path(PushDestination::from($validated['link_to']), $groupId);

        // A banner already pointing at a set can still be edited or switched off
        // after that set has ended.
        $current = $request->route('banner');
        $current = $current === null ? null : Banner::query()->whereKey($current)->value('link_url');

        if ($groupId !== null && $path !== $current) {
            $this->assertGroupOpens($groupId, $validated['starts_at'] ?? null);
        }

        return $path;
    }

    /** A set nobody can open would be a tap that leads nowhere. */
    private function assertGroupOpens(int $groupId, ?string $startsAt): void
    {
        $now = CarbonImmutable::now();
        $from = $startsAt === null ? $now : $now->max(CarbonImmutable::parse($startsAt));

        $group = QuestionGroup::query()
            ->inExamCategory(AdminCategory::id())
            ->withCount('questions')
            ->find($groupId);

        $problem = match (true) {
            $group === null => 'That question group does not exist in this exam category.',
            $group->questions_count === 0 => 'That question group has no questions in it yet.',
            ! $group->isLive($from) => 'That question group is not live when this banner starts. Check that it is active, and its dates.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['question_group_id' => $problem]);
        }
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
