<?php

namespace App\Services\WhatsApp;

use Illuminate\Contracts\Support\Arrayable;

/**
 * Provider-agnostic result of a send. Persist $waMessageId — delivery-status
 * webhooks reference it on every provider.
 *
 * @implements Arrayable<string, mixed>
 */
class WhatsAppResponse implements Arrayable
{
    /** @param array<string, mixed> $raw */
    public function __construct(
        public readonly string $driver,
        public readonly ?string $id = null,
        public readonly ?string $waMessageId = null,
        public readonly ?string $to = null,
        public readonly string $status = 'sent',
        public readonly array $raw = [],
    ) {}

    /** @return array<string, mixed> */
    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'driver'        => $this->driver,
            'id'            => $this->id,
            'wa_message_id' => $this->waMessageId,
            'to'            => $this->to,
            'status'        => $this->status,
        ];
    }
}
