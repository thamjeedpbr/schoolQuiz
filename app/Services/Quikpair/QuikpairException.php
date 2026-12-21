<?php

declare(strict_types=1);

namespace App\Services\Quikpair;

use RuntimeException;

/** A QuikPair API failure, carrying QuikPair's own `error.code`. */
final class QuikpairException extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly ?int $status = null)
    {
        parent::__construct($message);
    }
}
