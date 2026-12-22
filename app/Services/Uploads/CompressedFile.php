<?php

declare(strict_types=1);

namespace App\Services\Uploads;

/** A smaller copy of an upload, in a temporary file the caller must remove. */
final readonly class CompressedFile
{
    public function __construct(
        public string $path,
        /** Set when the format changed, so the file name must too. */
        public ?string $extension = null,
    ) {}
}
