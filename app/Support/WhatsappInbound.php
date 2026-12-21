<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\QuikpairConnection;

/**
 * The two things "Verify with WhatsApp" needs to work at all: a business
 * number for the student to message, and the webhook secret that lets us trust
 * QuikPair's report that the message arrived.
 *
 * Both come from the QuikPair connection (System -> WhatsApp), else from
 * WHATSAPP_VERIFY_NUMBER / QUIKPAIR_WEBHOOK_SECRET for a webhook registered by
 * hand. Without both, a family would get a wa.me link with no number in it, or
 * send a message the webhook then refuses - so the mode is refused in the
 * panel, and treated as off if either goes away later (AppSettings).
 */
final class WhatsappInbound
{
    /** E.164 digits of the number students message, or null when there is none. */
    public static function number(): ?string
    {
        $number = QuikpairConnection::current()?->number()
            ?? preg_replace('/\D+/', '', (string) config('whatsapp.inbound.number'));

        return $number === null || $number === '' ? null : $number;
    }

    /** The secret inbound webhooks are signed with, or null when there is none. */
    public static function secret(): ?string
    {
        $secret = (string) (QuikpairConnection::current()->webhook_secret ?? config('whatsapp.inbound.secret'));

        return $secret === '' ? null : $secret;
    }

    public static function ready(): bool
    {
        return self::number() !== null && self::secret() !== null;
    }

    /**
     * Whether we can hold a conversation, not just receive: everything ready()
     * needs, plus QuikPair as the sender (only it carries the WhatsApp assistant's
     * buttons and lists), with sending switched on. The WhatsApp assistant needs this.
     */
    public static function canConverse(): bool
    {
        return self::ready()
            && (bool) config('whatsapp.enabled', true)
            && filled(QuikpairConnection::current()?->api_key);
    }
}
