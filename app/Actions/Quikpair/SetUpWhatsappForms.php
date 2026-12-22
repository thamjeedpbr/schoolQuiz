<?php

declare(strict_types=1);

namespace App\Actions\Quikpair;

use App\Models\QuikpairConnection;
use App\Services\Quikpair\QuikpairClient;
use App\Services\Quikpair\QuikpairException;
use App\Services\WhatsappAssistant\QuizForm;
use App\Services\WhatsappAssistant\RegistrationForm;
use Illuminate\Support\Str;

/**
 * Creates the WhatsApp forms (registration and questions) at Meta, through
 * QuikPair - docs/whatsapp-assistant.md.
 *
 * Run on its own when QuikPair is connected, and from the panel's buttons.
 * QuikPair becomes each form's endpoint at Meta and forwards every screen to
 * our `whatsapp/flows/<form>`, signed with the one secret made here. Setting a
 * form up again (after a change to its definition, or after Meta found
 * problems) makes a new one and retires the old one only once the new one
 * exists, so families are never left without one.
 */
final class SetUpWhatsappForms
{
    /** The forms, and Meta's category for each. */
    public const FORMS = [
        'register' => ['name' => 'sign-up', 'categories' => ['SIGN_UP']],
        'quiz' => ['name' => 'questions', 'categories' => ['OTHER']],
    ];

    /**
     * Every form, each on its own: one failing (Meta refused it, or this app
     * has no public https address yet) is recorded against that form and the
     * rest still go ahead.
     */
    public function all(QuikpairConnection $connection): QuikpairConnection
    {
        foreach (array_keys(self::FORMS) as $form) {
            try {
                ($this)($connection, $form);
            } catch (QuikpairException $e) {
                $connection->forceFill([
                    "{$form}_flow_errors" => [['message' => "QuikPair could not create it ({$e->errorCode}): {$e->getMessage()}"]],
                ])->save();
            }
        }

        return $connection;
    }

    /** @throws QuikpairException */
    public function __invoke(QuikpairConnection $connection, string $form): QuikpairConnection
    {
        $secret = $connection->flow_data_secret ?: Str::random(48);
        $client = QuikpairClient::fromConfig($connection->api_key, $connection->base_url);

        $created = $client->createFlow([
            // Meta wants form names unique per account.
            'name' => config('app.name').' '.self::FORMS[$form]['name'].' '.now()->format('Y-m-d H:i:s'),
            'categories' => self::FORMS[$form]['categories'],
            'flow_json' => self::definition($form),
            'data_url' => self::dataUrl($form),
            'data_secret' => $secret,
        ]);

        $previous = $connection->getAttribute("{$form}_flow_id");

        $connection->forceFill([
            "{$form}_flow_id" => (string) ($created['id'] ?? ''),
            "{$form}_meta_flow_id" => isset($created['meta_flow_id']) ? (string) $created['meta_flow_id'] : null,
            "{$form}_flow_status" => strtolower((string) ($created['status'] ?? 'draft')),
            "{$form}_flow_errors" => array_values((array) ($created['validation_errors'] ?? [])) ?: null,
            'flow_data_secret' => $secret,
        ])->save();

        // Which layout Meta now holds, so answers are shaped to fit it.
        if ($form === 'register') {
            $connection->forceFill(['register_flow_version' => RegistrationForm::VERSION])->save();
        }

        if (filled($previous) && $previous !== $connection->getAttribute("{$form}_flow_id")) {
            try {
                $client->deprecateFlow((string) $previous);
            } catch (QuikpairException) {
                // The old form lingering at Meta harms nobody; it is no longer sent.
            }
        }

        return $connection;
    }

    /**
     * Re-read each form's status (Meta publishes, or blocks, after review).
     * Errors keep the last known status.
     */
    public function refresh(QuikpairConnection $connection): void
    {
        try {
            $flows = collect(QuikpairClient::fromConfig($connection->api_key, $connection->base_url)->flows())->keyBy('id');
        } catch (QuikpairException) {
            return;
        }

        foreach (array_keys(self::FORMS) as $form) {
            $flow = $flows->get((string) $connection->getAttribute("{$form}_flow_id"));

            if (is_array($flow) && isset($flow['status'])) {
                $connection->forceFill(["{$form}_flow_status" => strtolower((string) $flow['status'])])->save();
            }
        }
    }

    /** @return array<string, mixed> */
    public static function definition(string $form): array
    {
        return $form === 'quiz' ? QuizForm::definition() : RegistrationForm::definition();
    }

    /** Where QuikPair forwards a form's screens. Must be public https. */
    public static function dataUrl(string $form): string
    {
        $base = rtrim((string) config('whatsapp.drivers.quikpair.flow_base_url'), '/');

        return $base !== '' ? "{$base}/whatsapp/flows/{$form}" : route("whatsapp.flows.{$form}");
    }
}
