<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Where a help desk ticket stands. A student may keep writing on anything but a
 * closed ticket; writing on a resolved one reopens it.
 */
enum SupportTicketStatus: string
{
    use HasEnumHelpers;

    case New = 'new';
    case InProgress = 'in_progress';
    case Resolved = 'resolved';
    case Closed = 'closed';

    public function isOpen(): bool
    {
        return $this === self::New || $this === self::InProgress;
    }

    /** @return array{ml: string, en: string} */
    public function studentLabel(): array
    {
        return match ($this) {
            self::New => ['ml' => 'അയച്ചു', 'en' => 'Sent'],
            self::InProgress => ['ml' => 'പരിശോധിക്കുന്നു', 'en' => 'Being looked at'],
            self::Resolved => ['ml' => 'പരിഹരിച്ചു', 'en' => 'Resolved'],
            self::Closed => ['ml' => 'അവസാനിപ്പിച്ചു', 'en' => 'Closed'],
        };
    }
}
