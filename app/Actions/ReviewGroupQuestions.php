<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ContentStatus;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;

/**
 * Publish, unpublish, verify or un-verify questions from their group's screen.
 *
 * The question bank's own buttons, reachable from the set the questions belong
 * to: the same policy asked per question and the same approved/verified stamps.
 * Only questions in the group are touched, whatever ids are sent.
 */
final class ReviewGroupQuestions
{
    public const PUBLISH = 'publish';

    public const UNPUBLISH = 'unpublish';

    public const VERIFY = 'verify';

    public const UNVERIFY = 'unverify';

    public const ACTIONS = [self::PUBLISH, self::UNPUBLISH, self::VERIFY, self::UNVERIFY];

    /**
     * `unverified` counts questions now published that students still cannot
     * see, because being served takes both.
     *
     * @param  list<int>  $ids
     * @return array{changed: int, unchanged: int, refused: int, unverified: int}
     */
    public function __invoke(QuestionGroup $group, array $ids, string $action, User $user): array
    {
        $result = ['changed' => 0, 'unchanged' => 0, 'refused' => 0, 'unverified' => 0];
        $ability = in_array($action, [self::PUBLISH, self::UNPUBLISH], true) ? 'publish' : 'verify';

        foreach ($group->questions()->whereKey($ids)->get() as $question) {
            if ($user->cannot($ability, $question)) {
                $result['refused']++;

                continue;
            }

            // Already there: saving again would overwrite who approved or
            // verified it first, which is what those columns exist to keep.
            $changes = $this->changes($question, $action, $user);

            if ($changes === null) {
                $result['unchanged']++;
            } else {
                $question->forceFill($changes)->save();
                $result['changed']++;
            }

            if ($action === self::PUBLISH && ! $question->isVerified()) {
                $result['unverified']++;
            }
        }

        return $result;
    }

    /** @return array<string, mixed>|null null when the question is already in that state */
    private function changes(Question $question, string $action, User $user): ?array
    {
        $live = $question->status === ContentStatus::Active;

        return match ($action) {
            self::PUBLISH => $live ? null : [
                'status' => ContentStatus::Active,
                'approved_by' => $user->id,
                'approved_at' => now(),
            ],
            // Only a published question: a draft stays a draft, and an archived
            // one is not quietly brought back as "inactive".
            self::UNPUBLISH => $live ? ['status' => ContentStatus::Inactive] : null,
            self::VERIFY => $question->isVerified() ? null : [
                'verified_at' => now(),
                'verified_by' => $user->id,
            ],
            self::UNVERIFY => $question->isVerified() ? [
                'verified_at' => null,
                'verified_by' => null,
            ] : null,
            default => throw new \InvalidArgumentException("Unknown action [{$action}]."),
        };
    }
}
