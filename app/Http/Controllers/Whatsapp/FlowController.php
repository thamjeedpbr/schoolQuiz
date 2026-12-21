<?php

declare(strict_types=1);

namespace App\Http\Controllers\Whatsapp;

use App\Models\QuikpairConnection;
use App\Services\WhatsappAssistant\QuizForm;
use App\Services\WhatsappAssistant\RegistrationForm;
use App\Support\AppSettings;
use App\Support\QuikpairSignature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The WhatsApp forms' screens (registration and questions), forwarded by
 * QuikPair - docs/whatsapp-assistant.md.
 *
 * Not under api/v1 and not in its envelope: QuikPair hands our answer to Meta
 * as it is, and Meta reads `{screen, data}` and nothing else. Signed with the
 * forms' own secret (made when they were set up), not the webhook's; unsigned,
 * or with no form set up, everything is refused.
 */
final class FlowController
{
    public function register(Request $request, RegistrationForm $form): JsonResponse
    {
        return $this->answer($request, fn (array $body): array => $form->respond($body), ['screen' => 'CHILD', 'data' => [
            'error' => 'Sign-up on WhatsApp is closed for now. Please use the website.',
            'has_error' => true,
        ]]);
    }

    public function quiz(Request $request, QuizForm $form): JsonResponse
    {
        return $this->answer($request, fn (array $body): array => $form->respond($body), ['screen' => 'SUMMARY', 'data' => [
            'feedback' => '',
            'has_feedback' => false,
            'score' => 'Closed for now',
            'summary' => 'Questions on WhatsApp are closed for now. Please use the app.',
        ]]);
    }

    /**
     * @param  callable(array<string, mixed>): array<string, mixed>  $respond
     * @param  array<string, mixed>  $closed
     */
    private function answer(Request $request, callable $respond, array $closed): JsonResponse
    {
        if (! QuikpairSignature::valid($request, QuikpairConnection::current()?->flow_data_secret)) {
            return response()->json(['error' => 'Bad signature.'], 401);
        }

        if (! AppSettings::whatsappAssistantEnabled()) {
            return response()->json($closed);
        }

        /** @var array<string, mixed> $body */
        $body = (array) $request->json()->all();

        return response()->json($respond($body), 200, [], JSON_UNESCAPED_UNICODE);
    }
}
