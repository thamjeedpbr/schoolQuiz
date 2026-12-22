<?php

declare(strict_types=1);

namespace App\Services\Push;

/** What FCM made of one message. */
enum PushOutcome: string
{
    /** Accepted for delivery. */
    case Sent = 'sent';

    /** The device token is dead (app uninstalled, token rotated, another project's). Forget it. */
    case Invalid = 'invalid';

    /** Rate-limited or FCM was unwell: worth sending again later. */
    case Retry = 'retry';

    /** Refused for a reason retrying cannot fix. */
    case Failed = 'failed';
}
