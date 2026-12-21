<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * QuikPair's signature on what it sends us - webhooks and forwarded WhatsApp
 * form requests alike: `X-QuikPair-Signature: t=<unix>,v1=<hex>`, where
 * v1 = hmac_sha256(secret, "<t>.<raw body>"). Too old a `t` is refused, so a
 * captured request cannot be replayed later.
 */
final class QuikpairSignature
{
    public static function valid(Request $request, ?string $secret): bool
    {
        $header = (string) $request->header('X-QuikPair-Signature', '');

        if ((string) $secret === '' || $header === '') {
            return false;
        }

        $parts = [];

        foreach (explode(',', $header) as $pair) {
            [$k, $v] = array_pad(explode('=', trim($pair), 2), 2, '');
            $parts[$k] = $v;
        }

        $timestamp = (int) ($parts['t'] ?? 0);
        $given = $parts['v1'] ?? '';

        if ($timestamp === 0 || abs(time() - $timestamp) > (int) config('whatsapp.inbound.tolerance_seconds')) {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $timestamp.'.'.$request->getContent(), (string) $secret), $given);
    }
}
