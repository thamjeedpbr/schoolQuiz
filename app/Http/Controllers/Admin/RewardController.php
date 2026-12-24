<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\RewardType;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Reward;
use App\Services\Reports\RewardOverview;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;

/**
 * Daily-login and milestone rewards. Coins are a form field rather
 * than a JSON payload, for the same reason as badges.
 */
final class RewardController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return Reward::class;
    }

    protected function routeName(): string
    {
        return 'admin.rewards';
    }

    protected function viewPath(): string
    {
        return 'rewards';
    }

    protected function label(): string
    {
        return 'Reward';
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'type' => ['required', Rule::enum(RewardType::class)],
            'day_index' => ['nullable', 'integer', 'min:1', 'max:31'],
            'name' => ['nullable', 'array'],
            'name.ml' => ['nullable', 'string', 'max:100'],
            'name.en' => ['nullable', 'string', 'max:100'],
            'coins' => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
            'icon_image' => Reward::ICON_RULES,
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        // A file, not a column.
        unset($validated['icon_image']);

        $payload = [
            'coins' => (int) $validated['coins'],
            'badge_code' => null,
        ];

        unset($validated['coins']);

        return [...$validated, 'payload' => $payload];
    }

    /** @return Builder<Reward> */
    protected function query(Request $request): Builder
    {
        return Reward::query()->orderBy('type')->orderBy('day_index');
    }

    /** One picture each: a new upload replaces the old one. */
    protected function afterSave(Model $record, Request $request): void
    {
        $image = $request->file('icon_image');

        if ($record instanceof Reward && $image instanceof UploadedFile) {
            $record->addMedia($image)->toMediaCollection(Reward::ICON);
        }
    }

    /** Removes the picture and leaves the rest of the reward alone. */
    public function deleteIcon(Reward $reward): RedirectResponse
    {
        $reward->clearMediaCollection(Reward::ICON);

        return back()->with('status', 'Image removed.');
    }

    /** @return list<string> */
    protected function listWith(): array
    {
        return ['media'];
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return ['types' => RewardType::options()];
    }

    /**
     * The daily run as students see it, and how much it is claimed.
     *
     * @return array<string, mixed>
     */
    protected function indexData(): array
    {
        return app(RewardOverview::class)->summary();
    }

    protected function deletionBlockedBy(Model $record): ?string
    {
        /** @var Reward $record */
        return match (true) {
            $record->claims()->exists() => 'Students have claimed this reward, and deleting it would erase their claims. Untick Active instead.',
            default => null,
        };
    }
}
