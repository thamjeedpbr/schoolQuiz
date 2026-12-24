<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use App\Models\PushBroadcast;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Services\Push\PushSendLimit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The notification form: checks what was written, who it is for and when, then
 * sends or schedules it. The panel and the AI connector both come through here,
 * so they share one set of rules, one rate limit and one guard against the same
 * message going out twice.
 */
final class ComposePushBroadcast
{
    public function __construct(private readonly SendPushBroadcast $send) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  PushBroadcast|null  $replacing  a scheduled one being edited
     * @return PushBroadcast `wasRecentlyCreated` is false for a repeat of one just made
     */
    public function __invoke(array $input, User $by, ?PushBroadcast $replacing = null): PushBroadcast
    {
        $data = $this->validate($input);

        $account = null;

        if ($data['audience'] === 'account') {
            $account = User::findByLogin((string) $data['account'])
                ?? throw ValidationException::withMessages(['account' => 'No account has that email or phone number.']);
        }

        $destination = PushDestination::from($data['destination'] ?? PushDestination::Notifications->value);
        $repeat = isset($data['repeat']) ? PushRepeat::from($data['repeat']) : null;
        $until = isset($data['repeat_until']) ? CarbonImmutable::parse($data['repeat_until']) : null;
        $at = null;

        if (($data['when'] ?? 'now') === 'later') {
            $at = CarbonImmutable::parse((string) $data['scheduled_at']);

            if ($at->isPast()) {
                throw ValidationException::withMessages(['scheduled_at' => 'That time has already passed.']);
            }

            if ($repeat !== null && $until !== null && $until->endOfDay()->lessThan($at)) {
                throw ValidationException::withMessages(['repeat_until' => 'The last day is before the first one.']);
            }
        }

        if ($destination === PushDestination::QuestionGroup) {
            $this->assertGroupOpens((int) $data['question_group_id'], $at ?? CarbonImmutable::now(), $account);
        }

        $arguments = [
            ['ml' => $data['title_ml'] ?? null, 'en' => $data['title_en'] ?? null],
            ['ml' => $data['body_ml'] ?? null, 'en' => $data['body_en'] ?? null],
            $by,
            isset($data['grade_id']) ? (int) $data['grade_id'] : null,
            isset($data['medium']) ? Medium::from($data['medium']) : null,
            $account,
            $destination,
            isset($data['question_group_id']) ? (int) $data['question_group_id'] : null,
            isset($data['plan_audience']) ? PlanAudience::from($data['plan_audience']) : null,
            $at,
            $repeat,
            $until,
        ];

        return $replacing === null
            ? $this->create($arguments, $by)
            : $this->replace($arguments, $replacing);
    }

    /** @return array<string, list<mixed>> also a template's */
    public static function wordingRules(): array
    {
        $titleMax = (int) config('quiz.push.title_max');
        $bodyMax = (int) config('quiz.push.body_max');

        return [
            'title_en' => ['nullable', 'string', "max:{$titleMax}", 'required_without:title_ml'],
            'title_ml' => ['nullable', 'string', "max:{$titleMax}"],
            'body_en' => ['nullable', 'string', "max:{$bodyMax}", 'required_without:body_ml'],
            'body_ml' => ['nullable', 'string', "max:{$bodyMax}"],
        ];
    }

    /** @return array<string, string> */
    public static function wordingMessages(): array
    {
        return [
            'title_en.required_without' => 'Write a title in English, Malayalam or both.',
            'body_en.required_without' => 'Write the message in English, Malayalam or both.',
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function validate(array $input): array
    {
        return Validator::make($input, [
            ...self::wordingRules(),
            'destination' => ['nullable', Rule::enum(PushDestination::class)],
            'question_group_id' => ['nullable', 'integer', 'required_if:destination,'.PushDestination::QuestionGroup->value],
            'audience' => ['required', Rule::in(['everyone', 'account'])],
            'grade_id' => ['nullable', 'integer', Rule::exists('grades', 'id')],
            'medium' => ['nullable', Rule::enum(Medium::class)],
            'plan_audience' => ['nullable', Rule::enum(PlanAudience::class)],
            'account' => ['nullable', 'string', 'max:255', 'required_if:audience,account'],
            'when' => ['nullable', Rule::in(['now', 'later'])],
            'scheduled_at' => ['nullable', 'required_if:when,later', 'date_format:Y-m-d\TH:i'],
            'repeat' => ['nullable', Rule::enum(PushRepeat::class)],
            'repeat_until' => ['nullable', 'date_format:Y-m-d'],
        ], [
            ...self::wordingMessages(),
            'question_group_id.required_if' => 'Choose the question group it opens.',
            'account.required_if' => 'Give the email or phone number of the account to send to.',
            'scheduled_at.required_if' => 'Choose the date and time to send it.',
        ])->validate();
    }

    /**
     * Two clicks, or a client that gave up waiting and asked again, arrive as
     * two requests from one person. The lock on their row makes the second wait
     * for the first, and then it finds what the first one made.
     *
     * @param  array<int, mixed>  $arguments
     */
    private function create(array $arguments, User $by): PushBroadcast
    {
        return DB::transaction(function () use ($arguments, $by): PushBroadcast {
            User::query()->whereKey($by->id)->lockForUpdate()->value('id');

            $wanted = SendPushBroadcast::attributes(...$arguments);

            $same = PushBroadcast::query()
                ->where('sent_by', $by->id)
                ->where('created_at', '>', now()->subMinutes((int) config('quiz.push.repeat_guard_minutes')))
                ->whereNull('sent_from_id')
                ->whereNotIn('status', [PushBroadcast::CANCELLED, PushBroadcast::SKIPPED])
                ->latest('id')
                ->get()
                ->first(fn (PushBroadcast $made): bool => $made->sameAs($wanted));

            if ($same !== null) {
                return $same;
            }

            PushSendLimit::hit($by);

            return ($this->send)(...$arguments);
        }, attempts: 3); // the rate limit's cache rows can deadlock with another sender's
    }

    /**
     * Edited under a lock, so the scheduler cannot send the old text while the
     * new one is being saved.
     *
     * @param  array<int, mixed>  $arguments
     */
    private function replace(array $arguments, PushBroadcast $replacing): PushBroadcast
    {
        return DB::transaction(function () use ($arguments, $replacing): PushBroadcast {
            $waiting = PushBroadcast::query()->lockForUpdate()->find($replacing->id);

            if ($waiting?->status !== PushBroadcast::SCHEDULED) {
                throw ValidationException::withMessages(['broadcast' => 'Too late: it has already been sent or cancelled.']);
            }

            return ($this->send)(...[...$arguments, $waiting]);
        });
    }

    /** A set nobody can open would be a tap that leads nowhere. */
    private function assertGroupOpens(int $groupId, CarbonImmutable $at, ?User $account): void
    {
        $group = QuestionGroup::query()->withCount('questions')->find($groupId);

        $problem = match (true) {
            $group === null => 'That question group no longer exists.',
            $group->questions_count === 0 => 'That question group has no questions in it yet.',
            ! $group->isLive($at) => 'That question group is not live at the time this is sent. Check that it is active, and its dates.',
            $account !== null && ! $account->students()->whoMayOpen($group)->exists() => 'No child on that account can open this question group: check its class, medium and exam category.',
            default => null,
        };

        if ($problem !== null) {
            throw ValidationException::withMessages(['question_group_id' => $problem]);
        }
    }
}
