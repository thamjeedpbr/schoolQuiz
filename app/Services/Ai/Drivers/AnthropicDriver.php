<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Models\AiModel;
use App\Services\Ai\AiCompletion;
use App\Services\Ai\Contracts\AiProviderDriver;
use Illuminate\Support\Facades\Http;

final class AnthropicDriver implements AiProviderDriver
{
    public function generate(AiModel $model, string $system, string $user): AiCompletion
    {
        $response = Http::withHeaders([
            'x-api-key' => $model->api_key,
            'anthropic-version' => '2023-06-01',
        ])
            ->timeout((int) config('quiz.ai.timeout_seconds'))
            ->post('https://api.anthropic.com/v1/messages', [
                'model' => $model->model_id,
                'max_tokens' => (int) config('quiz.ai.max_output_tokens'),
                'temperature' => (float) config('quiz.ai.temperature'),
                'system' => $system,
                'messages' => [['role' => 'user', 'content' => $user]],
            ]);

        if ($response->failed()) {
            throw new \RuntimeException(
                'Anthropic: '.($response->json('error.message') ?? "HTTP {$response->status()}"),
            );
        }

        $text = $response->collect('content')
            ->where('type', 'text')
            ->implode('text');

        if ($text === '') {
            throw new \RuntimeException('Anthropic returned no text.');
        }

        return new AiCompletion(
            text: $text,
            promptTokens: (int) $response->json('usage.input_tokens', 0),
            completionTokens: (int) $response->json('usage.output_tokens', 0),
        );
    }
}
