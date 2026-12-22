<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/**
 * The Firebase service account that pushes are sent with.
 *
 * Pasted in the panel (System -> Push notifications) and kept encrypted in
 * `settings`; with none there, `FCM_CREDENTIALS` - a path to the JSON file, or
 * the JSON itself. The private key is never rendered back, only the project and
 * the account's address.
 *
 * Push is "on" exactly when this answers ready(): there is no separate switch,
 * so removing the account is how an administrator stops every push at once.
 */
final class PushCredentials
{
    public const SETTING = 'fcm_service_account';

    private const TOKEN_URI = 'https://oauth2.googleapis.com/token';

    public static function ready(): bool
    {
        return self::serviceAccount() !== null;
    }

    /** Whether the account in use came from the panel (and so can be removed there). */
    public static function fromPanel(): bool
    {
        return self::panelJson() !== null && self::parse((string) self::panelJson()) !== null;
    }

    /**
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    public static function serviceAccount(): ?array
    {
        $panel = self::panelJson();

        if ($panel !== null && ($parsed = self::parse($panel)) !== null) {
            return $parsed;
        }

        $env = self::envJson();

        return $env === null ? null : self::parse($env);
    }

    /**
     * Read a service-account JSON file's contents. Null when it is not one, or
     * its private key will not load - better refused when pasted than discovered
     * on the first push.
     *
     * @return array{project_id: string, client_email: string, private_key: string, token_uri: string}|null
     */
    public static function parse(string $json): ?array
    {
        $data = json_decode($json, true);

        if (! is_array($data) || ($data['type'] ?? null) !== 'service_account') {
            return null;
        }

        foreach (['project_id', 'client_email', 'private_key'] as $field) {
            if (! is_string($data[$field] ?? null) || $data[$field] === '') {
                return null;
            }
        }

        if (openssl_pkey_get_private($data['private_key']) === false) {
            return null;
        }

        $tokenUri = $data['token_uri'] ?? null;

        return [
            'project_id' => $data['project_id'],
            'client_email' => $data['client_email'],
            'private_key' => $data['private_key'],
            // Only Google's own token endpoint: a pasted file must not be able to
            // send our signed assertion somewhere else.
            'token_uri' => is_string($tokenUri) && str_starts_with($tokenUri, 'https://oauth2.googleapis.com/')
                ? $tokenUri
                : self::TOKEN_URI,
        ];
    }

    public static function store(string $json, ?int $userId): void
    {
        AppSettings::set(self::SETTING, Crypt::encryptString($json), $userId);
    }

    public static function forget(): void
    {
        AppSettings::forget(self::SETTING);
    }

    private static function panelJson(): ?string
    {
        $stored = AppSettings::get(self::SETTING);

        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            return Crypt::decryptString($stored);
        } catch (DecryptException) {
            // APP_KEY changed since it was saved: as good as not there.
            return null;
        }
    }

    private static function envJson(): ?string
    {
        $value = config('quiz.push.credentials');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        $value = trim($value);

        if (str_starts_with($value, '{')) {
            return $value;
        }

        $path = str_starts_with($value, '/') ? $value : base_path($value);

        return is_file($path) && is_readable($path) ? (string) file_get_contents($path) : null;
    }
}
