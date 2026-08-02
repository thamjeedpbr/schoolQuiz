<?php

declare(strict_types=1);

namespace App\Services\Ai;

/**
 * What every provider's reply is reduced to: the text, and what it cost.
 */
final readonly class AiCompletion
{
    public function __construct(
        public string $text,
        public int $promptTokens,
        public int $completionTokens,
    ) {}
}
