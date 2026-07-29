<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\RewardType;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\Reward;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Daily-login and milestone rewards. XP and coins are separate form fields rather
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
            'xp' => ['required', 'integer', 'min:0'],
            'coins' => ['required', 'integer', 'min:0'],
            'is_active' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        $payload = [
            'xp' => (int) $validated['xp'],
            'coins' => (int) $validated['coins'],
            'badge_code' => null,
        ];

        unset($validated['xp'], $validated['coins']);

        return [...$validated, 'payload' => $payload];
    }

    /** @return Builder<Reward> */
    protected function query(Request $request): Builder
    {
        return Reward::query()->orderBy('type')->orderBy('day_index');
    }

    /** @return array<string, mixed> */
    protected function formData(): array
    {
        return ['types' => RewardType::options()];
    }
}
