<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\AiProvider;
use App\Http\Controllers\Admin\Concerns\CrudController;
use App\Models\AiModel;
use App\Services\Ai\QuestionGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The model registry: which AI models exist, on whose keys. Admin only - the
 * whole resource is behind `can:viewAny,AiModel` in the routes, on top of the
 * panel's session auth.
 *
 * The API key is write-only: it is never rendered back into a form, and a
 * blank key on edit means "keep the one already stored".
 */
final class AiModelController extends AdminController
{
    use CrudController;

    protected function model(): string
    {
        return AiModel::class;
    }

    protected function routeName(): string
    {
        return 'admin.ai-models';
    }

    protected function viewPath(): string
    {
        return 'ai-models';
    }

    protected function label(): string
    {
        return 'AI model';
    }

    /**
     * The provider dropdown, plus what the form shows once one is chosen:
     * suggested model ids, where to get a key, whether there is a free tier.
     *
     * @return array<string, mixed>
     */
    protected function formData(): array
    {
        return [
            'providers' => AiProvider::options(),
            'providerMeta' => collect(AiProvider::cases())
                ->mapWithKeys(fn (AiProvider $p): array => [$p->value => [
                    'models' => $p->suggestedModels(),
                    'key_url' => $p->keyUrl(),
                    'free' => $p->hasFreeTier(),
                ]])
                ->all(),
        ];
    }

    /** @return array<string, mixed> */
    protected function rules(Request $request, ?Model $record = null): array
    {
        return [
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', Rule::enum(AiProvider::class)],
            'model_id' => ['required', 'string', 'max:150'],
            // Required the first time; on edit, blank keeps the stored key.
            'api_key' => [$record === null ? 'required' : 'nullable', 'string', 'max:500'],
            'is_active' => ['boolean'],
            'is_default' => ['boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    protected function attributes(array $validated, Request $request): array
    {
        if (($validated['api_key'] ?? null) === null || $validated['api_key'] === '') {
            unset($validated['api_key']);
        }

        return $validated;
    }

    /** Exactly one default - ticking it unticks the others. */
    protected function afterSave(Model $record, Request $request): void
    {
        /** @var AiModel $record */
        if ($record->is_default) {
            $record->makeDefault();
        }
    }

    /** The "test connection" button - one trivial round trip on the stored key. */
    public function test(AiModel $aiModel, QuestionGenerator $generator): RedirectResponse
    {
        try {
            $generator->testConnection($aiModel);
        } catch (\Throwable $e) {
            $aiModel->forceFill(['last_error' => mb_substr($e->getMessage(), 0, 500)])->save();

            return back()->withErrors(['api_key' => "Connection failed: {$e->getMessage()}"]);
        }

        $aiModel->forceFill(['last_used_at' => now(), 'last_error' => null])->save();

        return back()->with('status', "{$aiModel->name} answered - the key and model id work.");
    }
}
