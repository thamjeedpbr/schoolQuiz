<?php

namespace App\Services\WhatsApp;

use App\Jobs\SendWhatsAppMessage;
use App\Models\QuikpairConnection;
use App\Services\WhatsApp\Contracts\WhatsAppDriverContract;
use App\Services\WhatsApp\Drivers\AdamWhatsappService;
use App\Services\WhatsApp\Drivers\InfobipWhatsappService;
use App\Services\WhatsApp\Drivers\LogWhatsappService;
use App\Services\WhatsApp\Drivers\MetaWhatsappService;
use App\Services\WhatsApp\Drivers\Msg91WhatsappService;
use App\Services\WhatsApp\Drivers\QuikpairWhatsappService;
use Illuminate\Support\Manager;

/**
 * Entry point for WhatsApp sending. Resolves the driver named by
 * config('whatsapp.default') and forwards every contract method to it, so
 * switching providers is an env change:
 *
 *     WhatsApp::sendText($phone, 'Hello');            // active driver
 *     WhatsApp::driver('meta')->sendText(...);        // one-off override
 *     WhatsApp::queueText($phone, 'Hello');           // queued + retried
 *
 * Add a provider by writing a driver and either adding a createXDriver()
 * method here or calling WhatsApp::extend('x', fn () => new XService($cfg))
 * from a service provider — no call site changes.
 *
 * @method WhatsAppResponse sendText(string $to, string $text, array<string, mixed> $options = [])
 * @method WhatsAppResponse sendMedia(string $to, string $mediaUrl, string $type = 'image', array<string, mixed> $options = [])
 * @method WhatsAppResponse sendLocation(string $to, float $latitude, float $longitude, array<string, mixed> $options = [])
 * @method WhatsAppResponse sendTemplate(string $to, string $templateName, array<array-key, string> $parameters = [], array<string, mixed> $options = [])
 * @method WhatsAppResponse sendButtons(string $to, string $body, array<array-key, array<string, mixed>> $buttons, array<string, mixed> $options = [])
 * @method WhatsAppResponse sendList(string $to, string $body, array<array-key, array<string, mixed>> $sections, array<string, mixed> $options = [])
 * @method bool exists(string $phone)
 * @method bool supports(string $feature)
 */
class WhatsAppManager extends Manager
{
    public function getDefaultDriver(): string
    {
        // The master switch degrades to the log driver rather than throwing,
        // so notification code paths stay identical on local/staging.
        if (! $this->config->get('whatsapp.enabled', true)) {
            return 'log';
        }

        // A connection made with "Connect with QuikPair" in the panel wins over
        // WHATSAPP_DRIVER: connecting is the administrator choosing the sender.
        if (QuikpairConnection::current() !== null) {
            return 'quikpair';
        }

        return (string) $this->config->get('whatsapp.default', 'adam');
    }

    public function driver($driver = null): WhatsAppDriverContract
    {
        return parent::driver($driver);
    }

    /*
    |--------------------------------------------------------------------------
    | Queued sending
    |--------------------------------------------------------------------------
    |
    | Providers rate-limit per number (Adam: 20 msg/min with enforced jitter),
    | so anything fired from a scheduled command or a request should go through
    | the queue and let it drain.
    |
    */

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function queueText(string $to, string $text, array $options = [], ?string $driver = null): void
    {
        $this->queueSend('sendText', [$to, $text, $options], $driver);
    }

    /**
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function queueTemplate(string $to, string $templateName, array $parameters = [], array $options = [], ?string $driver = null): void
    {
        $this->queueSend('sendTemplate', [$to, $templateName, $parameters, $options], $driver);
    }

    /** @param list<mixed> $arguments */
    /** @param list<mixed> $arguments */
    public function queueSend(string $method, array $arguments, ?string $driver = null): void
    {
        SendWhatsAppMessage::dispatch($method, $arguments, $driver);
    }

    /**
     * Hold the message on the queue until $delay, mirroring Mail::later().
     *
     * This is how a reminder lands at the time it should rather than the time
     * the scheduler ran. Requires a queue worker to be running; delayed jobs
     * are not dispatched by the cron. Nothing in this app uses it yet — the
     * password-reset code is sent inline — so if you reach for it, add the
     * worker first or the message never leaves.
     *
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param list<mixed> $arguments
     */
    public function later($delay, string $method, array $arguments, ?string $driver = null): void
    {
        SendWhatsAppMessage::dispatch($method, $arguments, $driver)->delay($delay);
    }

    /**
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  array<string, mixed>  $options
     */
    public function laterText($delay, string $to, string $text, array $options = [], ?string $driver = null): void
    {
        $this->later($delay, 'sendText', [$to, $text, $options], $driver);
    }

    /**
     * @param  \DateTimeInterface|\DateInterval|int  $delay
     * @param  list<string>  $parameters
     * @param  array<string, mixed>  $options
     */
    public function laterTemplate($delay, string $to, string $templateName, array $parameters = [], array $options = [], ?string $driver = null): void
    {
        $this->later($delay, 'sendTemplate', [$to, $templateName, $parameters, $options], $driver);
    }

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    */

    protected function createAdamDriver(): AdamWhatsappService
    {
        return new AdamWhatsappService($this->driverConfig('adam'));
    }

    protected function createMetaDriver(): MetaWhatsappService
    {
        return new MetaWhatsappService($this->driverConfig('meta'));
    }

    protected function createMsg91Driver(): Msg91WhatsappService
    {
        return new Msg91WhatsappService($this->driverConfig('msg91'));
    }

    protected function createInfobipDriver(): InfobipWhatsappService
    {
        return new InfobipWhatsappService($this->driverConfig('infobip'));
    }

    protected function createQuikpairDriver(): QuikpairWhatsappService
    {
        $connection = QuikpairConnection::current();

        return new QuikpairWhatsappService([
            'api_key' => $connection?->api_key,
            'base_url' => $connection->base_url ?? $this->config->get('whatsapp.drivers.quikpair.base_url'),
        ]);
    }

    protected function createLogDriver(): LogWhatsappService
    {
        return new LogWhatsappService($this->driverConfig('log'));
    }

    /** @return array<string, mixed> */
    protected function driverConfig(string $driver): array
    {
        return (array) $this->config->get("whatsapp.drivers.{$driver}", []);
    }
}
