<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Enums\AiProvider;
use App\Services\Ai\Contracts\AiProviderDriver;
use App\Services\Ai\Drivers\AnthropicDriver;
use App\Services\Ai\Drivers\GeminiDriver;
use App\Services\Ai\Drivers\OpenAiCompatibleDriver;

final class DriverFactory
{
    public function for(AiProvider $provider): AiProviderDriver
    {
        return match ($provider) {
            AiProvider::Anthropic => new AnthropicDriver,
            AiProvider::Gemini => new GeminiDriver,
            // Everything else speaks OpenAI's dialect and differs only in the
            // facts the provider enum carries.
            default => new OpenAiCompatibleDriver,
        };
    }
}
