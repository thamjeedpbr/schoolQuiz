<?php

declare(strict_types=1);

namespace App\Services\Ai\Contracts;

use App\Models\AiModel;
use App\Services\Ai\AiCompletion;

/**
 * One provider's HTTP dialect, and nothing else.
 *
 * A driver takes a system prompt and a user prompt and returns the model's raw
 * text plus token counts. Prompt building, JSON parsing and validation all live
 * above this line in QuestionGenerator, so adding a provider is exactly one
 * class translating two strings into that provider's request shape.
 */
interface AiProviderDriver
{
    /** @throws \RuntimeException when the provider refuses or the reply has no text */
    public function generate(AiModel $model, string $system, string $user): AiCompletion;
}
