<?php

declare(strict_types=1);

namespace App\Services\Ai\Drivers;

use App\Models\AiModel;
use App\Services\Ai\AiCompletion;
use App\Services\Ai\Contracts\AiProviderDriver;
use Illuminate\Support\Facades\Http;

final class GeminiDriver implements AiProviderDriver
{
    public function generate(AiModel $model, string $system, string $user): AiCompletion
    {
        // The key travels in a header, not the query string, so it can never
        // land in an access log.
        $response = Http::withHeaders(['x-goog-api-key' => $model->api_key])
            ->timeout((int) config('quiz.ai.timeout_seconds'))
            ->post(
                "https://generativelanguage.googleapis.com/v1beta/models/{$model->model_id}:generateContent",
                [
                    'system_instruction' => ['parts' => [['text' => $system]]],
                    'contents' => [['parts' => [['text' => $user]]]],
                    'generationConfig' => [
                        'temperature' => (float) config('quiz.ai.temperature'),
                        'maxOutputTokens' => (int) config('quiz.ai.max_output_tokens'),
                        'responseMimeType' => 'application/json',
                    ],
                ],
            );

        if ($response->failed()) {
            throw new \RuntimeException(
                'Gemini: '.($response->json('error.message') ?? "HTTP {$response->status()}"),
            );
        }

        $text = $response->collect('candidates.0.content.parts')->implode('text');

        if ($text === '') {
            throw new \RuntimeException('Gemini returned no text.');
        }

        return new AiCompletion(
            text: $text,
            promptTokens: (int) $response->json('usageMetadata.promptTokenCount', 0),
            completionTokens: (int) $response->json('usageMetadata.candidatesTokenCount', 0),
        );
    }
}
