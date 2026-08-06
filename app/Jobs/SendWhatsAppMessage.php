<?php

namespace App\Jobs;

use App\Services\WhatsApp\Exceptions\UnsupportedFeatureException;
use App\Services\WhatsApp\Exceptions\WhatsAppException;
use App\Services\WhatsApp\WhatsAppManager;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Sends one WhatsApp message off the request/command path.
 *
 * Providers cap sends per number (Adam: 20 msg/min, jitter enforced), so
 * scheduled commands queue every message and let the worker drain them at the
 * allowed rate instead of bursting — bursting fails and risks the number.
 */
class SendWhatsAppMessage implements ShouldQueue
{
    use Queueable;

    public int $tries;

    /**
     * @param  string  $method     Contract method, e.g. "sendText".
     * @param  list<mixed>  $arguments  Positional arguments for that method.
     * @param  ?string $driver     Force a provider; null uses the configured default.
     */
    public function __construct(
        public string $method,
        public array $arguments,
        public ?string $driver = null,
    ) {
        $this->tries = (int) config('whatsapp.queue.tries', 3);
        $this->onConnection(config('whatsapp.queue.connection'));
        $this->onQueue(config('whatsapp.queue.name', 'whatsapp'));
    }

    /** Widening backoff — a rate-limited number needs room, not a tighter loop. */
    /** @return list<int> */
    /** @return list<int> */
    public function backoff(): array
    {
        return [60, 300, 900];
    }

    public function handle(WhatsAppManager $whatsapp): void
    {
        try {
            $whatsapp->driver($this->driver)->{$this->method}(...$this->arguments);
        } catch (UnsupportedFeatureException $e) {
            // Retrying cannot help — the driver simply cannot do this.
            $this->fail($e);
        } catch (WhatsAppException $e) {
            $context = [
                'driver'     => $e->getDriver(),
                'code'       => $e->getErrorCode(),
                'request_id' => $e->getRequestId(),
                'to'         => $this->arguments[0] ?? null,
            ];

            if (! $e->isRetryable()) {
                Log::warning("[whatsapp] permanent failure: {$e->getMessage()}", $context);
                $this->fail($e);

                return;
            }

            Log::info("[whatsapp] retryable failure: {$e->getMessage()}", $context);

            // Honour the provider's own back-off when it gives one.
            $this->release($e->retryAfter() ?? 60);
        }
    }
}
