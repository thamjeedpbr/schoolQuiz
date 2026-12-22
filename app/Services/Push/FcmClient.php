<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Support\PushCredentials;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Firebase Cloud Messaging, HTTP v1 API - one request per device, which is the
 * only way v1 sends.
 *
 * Authenticates as the service account: a JWT signed with its private key is
 * swapped at Google for an hour's access token, which is cached and reused.
 * No SDK - two HTTP calls and openssl are the whole of it.
 */
final class FcmClient
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    /**
     * Send many messages at once, `concurrency` in flight at a time.
     *
     * @param  array<int, array<string, mixed>>  $messages  keyed by device id
     * @return array<int, PushOutcome> keyed the same way
     */
    public function sendMany(array $messages): array
    {
        if ($messages === []) {
            return [];
        }

        $account = PushCredentials::serviceAccount()
            ?? throw new PushException('No Firebase service account is set up.');

        $url = "https://fcm.googleapis.com/v1/projects/{$account['project_id']}/messages:send";
        $token = $this->accessToken($account);
        $outcomes = [];

        foreach (array_chunk($messages, max(1, (int) config('quiz.push.concurrency')), true) as $chunk) {
            $responses = Http::pool(function (Pool $pool) use ($chunk, $url, $token): array {
                $requests = [];

                foreach ($chunk as $id => $message) {
                    $requests[] = $pool->as((string) $id)
                        ->withToken($token)
                        ->acceptJson()
                        ->timeout(10)
                        ->post($url, ['message' => $message]);
                }

                return $requests;
            });

            foreach ($responses as $id => $response) {
                $outcome = $response instanceof Response ? self::outcome($response) : PushOutcome::Retry;

                // An access token that stopped working mid-hour: fetch a fresh
                // one next time rather than failing every send until it expires.
                if ($response instanceof Response && $response->status() === 401) {
                    Cache::forget(self::cacheKey($account));
                }

                $outcomes[(int) $id] = $outcome;
            }
        }

        return $outcomes;
    }

    /**
     * Prove the service account works: Google issues it a token. Null on
     * success, otherwise what went wrong, in words for the panel.
     */
    public function check(): ?string
    {
        $account = PushCredentials::serviceAccount();

        if ($account === null) {
            return 'No Firebase service account is set up.';
        }

        Cache::forget(self::cacheKey($account));

        try {
            $this->accessToken($account);
        } catch (PushException $e) {
            return $e->getMessage();
        }

        return null;
    }

    public static function outcome(Response $response): PushOutcome
    {
        if ($response->successful()) {
            return PushOutcome::Sent;
        }

        $status = $response->status();
        $code = self::fcmErrorCode($response);
        $message = (string) $response->json('error.message', '');

        return match (true) {
            // The app was uninstalled or the token rotated.
            $code === 'UNREGISTERED', $status === 404 => PushOutcome::Invalid,
            // A token from another Firebase project.
            $code === 'SENDER_ID_MISMATCH' => PushOutcome::Invalid,
            // A malformed token. Any other 400 is our message's fault, and must
            // not cost the family their device.
            $status === 400 && str_contains(strtolower($message), 'registration token') => PushOutcome::Invalid,
            $status === 401, $status === 429, $status >= 500,
            in_array($code, ['QUOTA_EXCEEDED', 'UNAVAILABLE', 'INTERNAL'], true) => PushOutcome::Retry,
            default => PushOutcome::Failed,
        };
    }

    /**
     * @param  array{project_id: string, client_email: string, private_key: string, token_uri: string}  $account
     */
    private function accessToken(array $account): string
    {
        $key = self::cacheKey($account);
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $now = time();
        $assertion = self::jwt([
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => $account['token_uri'],
            'iat' => $now,
            'exp' => $now + 3600,
        ], $account['private_key']);

        $response = Http::asForm()->acceptJson()->timeout(10)->post($account['token_uri'], [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $assertion,
        ]);

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            $why = $response->json('error_description') ?? $response->json('error') ?? 'HTTP '.$response->status();

            throw new PushException('Google refused the Firebase service account: '.(is_string($why) ? $why : 'unknown error').'.');
        }

        // Refreshed five minutes early, so a send never carries one about to lapse.
        Cache::put($key, $token, max(60, (int) $response->json('expires_in', 3600) - 300));

        return $token;
    }

    /** @param  array<string, mixed>  $claims */
    private static function jwt(array $claims, string $privateKey): string
    {
        $segments = [
            self::base64Url((string) json_encode(['alg' => 'RS256', 'typ' => 'JWT'])),
            self::base64Url((string) json_encode($claims)),
        ];

        $signature = '';

        if (! openssl_sign(implode('.', $segments), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new PushException('The Firebase service account private key could not sign.');
        }

        $segments[] = self::base64Url($signature);

        return implode('.', $segments);
    }

    private static function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    /** @param  array{client_email: string, project_id: string}  $account */
    private static function cacheKey(array $account): string
    {
        return 'fcm_access_token:'.sha1($account['project_id'].'|'.$account['client_email']);
    }

    private static function fcmErrorCode(Response $response): ?string
    {
        foreach ((array) $response->json('error.details', []) as $detail) {
            if (is_array($detail) && is_string($detail['errorCode'] ?? null)) {
                return $detail['errorCode'];
            }
        }

        $status = $response->json('error.status');

        return is_string($status) ? $status : null;
    }
}
