<?php

namespace App\Facades;

use App\Services\WhatsApp\Contracts\WhatsAppDriverContract;
use App\Services\WhatsApp\WhatsAppManager;
use App\Services\WhatsApp\WhatsAppResponse;
use Illuminate\Support\Facades\Facade;

/**
 * @method static WhatsAppDriverContract driver(string|null $driver = null)
 * @method static WhatsAppManager extend(string $driver, \Closure $callback)
 * @method static WhatsAppResponse sendText(string $to, string $text, array<string, mixed> $options = [])
 * @method static WhatsAppResponse sendMedia(string $to, string $mediaUrl, string $type = 'image', array<string, mixed> $options = [])
 * @method static WhatsAppResponse sendLocation(string $to, float $latitude, float $longitude, array<string, mixed> $options = [])
 * @method static WhatsAppResponse sendTemplate(string $to, string $templateName, array<array-key, string> $parameters = [], array<string, mixed> $options = [])
 * @method static WhatsAppResponse sendButtons(string $to, string $body, array<string, mixed> $buttons, array<string, mixed> $options = [])
 * @method static WhatsAppResponse sendList(string $to, string $body, array<string, mixed> $sections, array<string, mixed> $options = [])
 * @method static bool exists(string $phone)
 * @method static bool supports(string $feature)
 * @method static void queueText(string $to, string $text, array<string, mixed> $options = [], string|null $driver = null)
 * @method static void queueTemplate(string $to, string $templateName, array<array-key, string> $parameters = [], array<string, mixed> $options = [], string|null $driver = null)
 * @method static void queueSend(string $method, array<string, mixed> $arguments, string|null $driver = null)
 * @method static void later(\DateTimeInterface|\DateInterval|int $delay, string $method, array<string, mixed> $arguments, string|null $driver = null)
 * @method static void laterText(\DateTimeInterface|\DateInterval|int $delay, string $to, string $text, array<string, mixed> $options = [], string|null $driver = null)
 * @method static void laterTemplate(\DateTimeInterface|\DateInterval|int $delay, string $to, string $templateName, array<string, mixed> $parameters = [], array<string, mixed> $options = [], string|null $driver = null)
 *
 * @see WhatsAppManager
 */
class WhatsApp extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return WhatsAppManager::class;
    }
}
