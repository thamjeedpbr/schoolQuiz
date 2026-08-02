<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Enums\AiProvider;
use App\Models\AiModel;
use App\Services\Ai\AiCompletion;
use App\Services\Ai\Contracts\AiProviderDriver;
use Illuminate\Support\Facades\Http;

/**
 * OpenAI's /chat/completions, and every gateway that speaks it - OpenRouter,
 * Groq, DeepSeek, GitHub Models.
 *
 * They differ in a base URL, the name of the output cap, and whether JSON mode
 * is honoured; all three are facts on AiProvider. So a new OpenAI-compatible
 * provider costs one enum case and no code at all, and none of them can drift
 * apart in how a reply is read.
 */
final class OpenAiCompatibleDriver implements AiProviderDriver
{
    public function generate(AiModel $model, string $system, string $user): AiCompletion
    {
        $provider = $model->provider;

        $payload = [
            'model' => $model->model_id,
            $provider->maxTokensParam() => (int) config('quiz.ai.max_output_tokens'),
            'temperature' => (float) config('quiz.ai.temperature'),
            'messages' => [
                ['role' => 'system', 'content' => $system],
                ['role' => 'user', 'content' => $user],
            ],
        ];

        if ($provider->supportsJsonMode()) {
            $payload['response_format'] = ['type' => 'json_object'];
        }

        $response = Http::withToken($model->api_key)
            ->withHeaders($this->headers($provider))
            ->timeout((int) config('quiz.ai.timeout_seconds'))
            ->post($provider->baseUrl().'/chat/completions', $payload);

        if ($response->failed()) {
            throw new \RuntimeException(
                $provider->label().': '.($response->json('error.message') ?? "HTTP {$response->status()}"),
            );
        }

        // A gateway can answer 200 and still carry an error in the body - a
        // model that is out of free quota, or one it could not route to.
        if (($error = $response->json('error.message')) !== null) {
            throw new \RuntimeException($provider->label().': '.$error);
        }

        $text = (string) $response->json('choices.0.message.content', '');

        if (trim($text) === '') {
            throw new \RuntimeException($provider->label().' returned no text.');
        }

        return new AiCompletion(
            text: $text,
            promptTokens: (int) $response->json('usage.prompt_tokens', 0),
            completionTokens: (int) $response->json('usage.completion_tokens', 0),
        );
    }

    /**
     * OpenRouter asks callers to identify themselves; it is optional, and
     * sending it keeps this app's usage attributable on their dashboard.
     *
     * @return array<string, string>
     */
    private function headers(AiProvider $provider): array
    {
        if ($provider !== AiProvider::OpenRouter) {
            return [];
        }

        return [
            'HTTP-Referer' => (string) config('app.url'),
            'X-Title' => (string) config('app.name'),
        ];
    }
}
