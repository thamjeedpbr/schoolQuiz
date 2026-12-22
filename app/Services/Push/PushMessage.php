<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\DeviceToken;
use App\Support\Locale;

/**
 * Builds the FCM v1 message for one device.
 *
 * A notification is stored in every language; a push has to arrive in one,
 * because the phone shows it before the app is running. That one is the
 * language the app was in when the device registered.
 *
 * Nothing about colour or layout goes in: the app and the website draw their
 * own notifications in the house style (see CLAUDE.md).
 */
final class PushMessage
{
    /** Payload keys that are display text rather than something the app acts on. */
    private const NOT_DATA = ['title', 'body', 'icon', 'student_name'];

    /**
     * @param  array<string, string|null>  $title
     * @param  array<string, string|null>  $body
     * @param  array<string, string>  $data
     * @param  int|null  $ttl  seconds a switched-off phone may still get it for
     * @return array<string, mixed>
     */
    public static function for(DeviceToken $device, array $title, array $body, array $data = [], ?int $ttl = null): array
    {
        $locale = Locale::isSupported($device->locale) ? $device->locale : Locale::fallback();

        $message = [
            'token' => $device->token,
            'notification' => [
                'title' => Locale::pick($title, $locale) ?? '',
                'body' => Locale::pick($body, $locale) ?? '',
            ],
            'android' => [
                'priority' => 'high',
                'notification' => ['sound' => 'default'],
            ],
        ];

        if ($data !== []) {
            $message['data'] = $data;
        }

        $link = (string) config('quiz.push.web_link');

        // Always the inbox: only a website version from before destinations reads
        // it. A newer one goes by `data`. FCM refuses a link that is not https,
        // and refuses the whole message with it.
        if (str_starts_with($link, 'https://')) {
            $message['webpush'] = ['fcm_options' => ['link' => $link]];
        }

        if ($ttl !== null) {
            $message['android']['ttl'] = "{$ttl}s";
            $message['webpush']['headers'] = ['TTL' => (string) $ttl];
        }

        return $message;
    }

    /**
     * The part of a stored notification the app needs to act on a tap - which
     * child, which ticket, which badge, and where to go (`destination`). FCM data
     * values must be strings, so a list (`student_ids`) goes as "3,5".
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function data(array $payload, ?string $notificationId): array
    {
        $data = [];

        foreach ($payload as $key => $value) {
            if ($key === 'student_ids' && is_array($value)) {
                $value = implode(',', $value);
            }

            if (in_array($key, self::NOT_DATA, true) || ! is_scalar($value)) {
                continue;
            }

            $data[$key] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        if ($notificationId !== null) {
            $data['notification_id'] = $notificationId;
        }

        return $data;
    }
}
