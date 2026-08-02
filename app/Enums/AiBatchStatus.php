<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * The life of one "Generate" click.
 *
 *   pending → generating → ready | partially_failed | failed
 *                          ready | partially_failed → confirmed | discarded
 *
 * `partially_failed` means some chunks produced questions and some did not -
 * the reviewer still gets a preview of what survived rather than nothing.
 */
enum AiBatchStatus: string
{
    use HasEnumHelpers;

    case Pending = 'pending';
    case Generating = 'generating';
    case Ready = 'ready';
    case PartiallyFailed = 'partially_failed';
    case Failed = 'failed';
    case Confirmed = 'confirmed';
    case Discarded = 'discarded';

    /** Still working - the batch page should keep polling. */
    public function isRunning(): bool
    {
        return $this === self::Pending || $this === self::Generating;
    }

    /** Drafts exist and may still be reviewed and confirmed. */
    public function isReviewable(): bool
    {
        return $this === self::Ready || $this === self::PartiallyFailed;
    }
}
