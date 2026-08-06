<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the forgot-password endpoint reports back.
 *
 * Note `NotRegistered`: this endpoint DOES tell the caller when no account uses
 * the address or number given. That is a deliberate product decision, taken
 * knowing the trade-off - it makes an unauthenticated endpoint able to answer
 * "is this family registered?" one guess at a time. What keeps that bounded is
 * the `auth` rate limiter on the route; if that limiter is ever loosened, this
 * is the thing it was protecting.
 *
 * `NotOnWhatsApp` needs no such caveat: it is a fact about the number rather
 * than about us, true whether or not an account exists.
 */
enum PasswordResetDelivery: string
{
    case Sent = 'sent';
    case NotRegistered = 'not_registered';
    case NotOnWhatsApp = 'not_on_whatsapp';
}
