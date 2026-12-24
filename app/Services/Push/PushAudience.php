<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Enums\PushDestination;
use App\Enums\UserStatus;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who an announcement goes to, and which of their children it is for.
 *
 * Families, not staff: an account with a child on it. A class, a medium or a
 * plan narrows to accounts with a child who matches ALL of them, and an
 * announcement that opens a question group goes only where a child can open it.
 */
final class PushAudience
{
    /** @return Builder<User> */
    public static function accounts(PushBroadcast $broadcast): Builder
    {
        if ($broadcast->user_id !== null) {
            return User::query()->whereKey($broadcast->user_id);
        }

        return User::query()
            ->where('status', UserStatus::Active)
            ->whereIn('users.id', self::students($broadcast)->select('students.user_id'));
    }

    /**
     * How many it would go to as things stand: families (each gets it in the
     * app's inbox), and how many Android phones and browsers they have.
     *
     * @return array{families: int, devices: int}
     */
    public static function reach(PushBroadcast $broadcast): array
    {
        return [
            'families' => self::accounts($broadcast)->count(),
            'devices' => DeviceToken::query()
                ->whereIn('user_id', self::accounts($broadcast)->select('users.id'))
                ->whereIn('platform', config('quiz.push.platforms'))
                ->count(),
        ];
    }

    /**
     * The children it is about, per account - so a tap can open it as one of
     * them. Null when it is for any child, whoever is answering right now.
     *
     * @param  list<int>  $accountIds
     * @return array<int, list<int>>|null
     */
    public static function children(PushBroadcast $broadcast, array $accountIds): ?array
    {
        if ($broadcast->grade_id === null && $broadcast->medium === null
            && $broadcast->plan_audience === null && $broadcast->destination !== PushDestination::QuestionGroup) {
            return null;
        }

        $students = self::students($broadcast)->whereIn('user_id', $accountIds);
        $children = [];

        foreach ($students->orderByDesc('is_default')->orderBy('id')->get(['id', 'user_id']) as $student) {
            $children[(int) $student->user_id][] = $student->id;
        }

        return $children;
    }

    /** @return Builder<Student> */
    private static function students(PushBroadcast $broadcast): Builder
    {
        $students = Student::query();

        if ($broadcast->grade_id !== null) {
            $students->where('students.grade_id', $broadcast->grade_id);
        }

        if ($broadcast->medium !== null) {
            $students->where('students.medium_preference', $broadcast->medium);
        }

        $broadcast->plan_audience?->narrow($students);

        if ($broadcast->destination === PushDestination::QuestionGroup) {
            $group = QuestionGroup::query()->find($broadcast->destination_id);

            $group === null ? $students->whereRaw('1 = 0') : $students->whoMayOpen($group);
        }

        return $students;
    }
}
