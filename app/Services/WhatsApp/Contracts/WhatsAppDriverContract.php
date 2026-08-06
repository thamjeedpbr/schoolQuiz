<?php

namespace App\Services\WhatsApp\Contracts;

use App\Services\WhatsApp\WhatsAppResponse;

/**
 * Every WhatsApp provider implements this. Call sites depend on the contract
 * (via the WhatsApp facade / WhatsAppManager) and never on a concrete driver,
 * so moving from Adam to Meta/MSG91/Infobip is a config change.
 *
 * Drivers THROW App\Services\WhatsApp\Exceptions\WhatsAppException on failure
 * — mirroring Mail::send() — and return a WhatsAppResponse on success.
 */
interface WhatsAppDriverContract
{
    /** Short driver key, e.g. "adam". */
    public function name(): string;

    /**
     * Whether this provider supports a capability. Use before calling a method
     * that only some providers implement (templates, existence checks, polls).
     *
     * @see \App\Services\WhatsApp\Feature
     */
    public function supports(string $feature): bool;

    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendText(string $to, string $text, array $options = []): WhatsAppResponse;

    /**
     * @param  string  $type  image|video|document|audio|sticker
     * @param  array   $options  caption, filename, reply_to, idempotency_key
     * @param array<string, mixed> $options
     */
    public function sendMedia(string $to, string $mediaUrl, string $type = 'image', array $options = []): WhatsAppResponse;

    /** @param array $options name, address */
    /** @param array<string, mixed> $options */
    /** @param array<string, mixed> $options */
    public function sendLocation(string $to, float $latitude, float $longitude, array $options = []): WhatsAppResponse;

    /**
     * Pre-approved template message (Meta/MSG91/Infobip). Providers on the
     * unofficial protocol do not have templates — check supports() first.
     *
     * @param  array  $parameters  Ordered body placeholder values.
     * @param  array  $options     language, header_parameters, buttons, namespace
     * @param array<string, mixed> $options
     * @param array<array-key, string> $parameters
     */
    public function sendTemplate(string $to, string $templateName, array $parameters = [], array $options = []): WhatsAppResponse;

    /**
     * @param  array  $buttons  [['id' => 'sales', 'title' => 'Sales'], ...] max 3
     * @param  array  $options  header, footer
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $buttons
     */
    public function sendButtons(string $to, string $body, array $buttons, array $options = []): WhatsAppResponse;

    /**
     * @param  array  $sections  [['title' => 'Support', 'rows' => [['id','title','description']]], ...]
     * @param  array  $options   header, footer, button
     * @param array<string, mixed> $options
     * @param array<array-key, array<string, mixed>> $sections
     */
    public function sendList(string $to, string $body, array $sections, array $options = []): WhatsAppResponse;

    /** Is this number reachable on WhatsApp? Providers without the check return true. */
    public function exists(string $phone): bool;
}
