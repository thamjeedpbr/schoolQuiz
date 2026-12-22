<?php

declare(strict_types=1);

namespace App\Enums;

use App\Enums\Concerns\HasEnumHelpers;

/**
 * Where an answer was given. Points, streaks and rankings never look at it: an
 * answer scores the same wherever it came from. It exists so the app's own
 * activity counts (`me/stats`) can leave out what the child did on WhatsApp.
 */
enum AnswerSource: string
{
    use HasEnumHelpers;

    case App = 'app';
    case Whatsapp = 'whatsapp';
}
