<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Badge;
use App\Models\Banner;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Reward;
use App\Models\Subject;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * One-time-style upload links: a signed, expiring URL that puts pictures on ONE
 * question, group, banner, subject, badge or reward, as the user who asked for it.
 *
 * Neither Claude (for a connector added by URL) nor ChatGPT reliably hands a
 * chat attachment to a remote tool, so the assistant gives the person a link,
 * and the photo travels from their device straight to this server. Claude Code
 * can POST a local file to the same link.
 */
final class UploadLinks
{
    public const TARGETS = ['question_image', 'group_photos', 'group_icon', 'banner_image', 'subject_icon', 'badge_image', 'reward_image'];

    public static function minutes(): int
    {
        return (int) config('mcp.upload_link_minutes', 30);
    }

    public static function make(string $target, int $id, User $user): string
    {
        return URL::temporarySignedRoute('mcp.upload', now()->addMinutes(self::minutes()), [
            'target' => $target,
            'id' => $id,
            'user' => $user->id,
        ]);
    }

    public static function subject(string $target, int $id): Question|QuestionGroup|Banner|Subject|Badge|Reward|null
    {
        return match ($target) {
            'question_image' => Question::query()->find($id),
            'group_photos', 'group_icon' => QuestionGroup::query()->find($id),
            'banner_image' => Banner::query()->find($id),
            'subject_icon' => Subject::query()->find($id),
            'badge_image' => Badge::query()->find($id),
            'reward_image' => Reward::query()->find($id),
            default => null,
        };
    }
}
