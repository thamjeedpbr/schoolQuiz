<?php

declare(strict_types=1);

namespace App\Services\Push;

use RuntimeException;

/** Pushes cannot be sent at all - no service account, or Google refused it. */
final class PushException extends RuntimeException {}
