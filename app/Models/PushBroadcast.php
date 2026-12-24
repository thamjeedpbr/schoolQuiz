<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Medium;
use App\Enums\PlanAudience;
use App\Enums\PushDestination;
use App\Enums\PushRepeat;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One announcement an administrator sent from System -> Push notifications.
 *
 * Every targeted account gets it in the app's inbox; each of their Android and
 * browser devices also gets a push. The counters fill in as the queue works
 * through it.
 *
 * Sent at once, or `scheduled` for a moment that `push:send-due` picks up. A
 * repeating one is a row per occurrence: sending one schedules the next, so
 * there is never more than one waiting, and cancelling it ends the series.
 * "Send now" on one sends a copy and leaves the series alone (SendScheduledPushNow).
 *
 * @property int $id
 * @property array<string, string> $title
 * @property array<string, string> $body
 * @property PushDestination $destination
 * @property int|null $destination_id
 * @property int|null $grade_id
 * @property Medium|null $medium
 * @property PlanAudience|null $plan_audience
 * @property int|null $user_id
 * @property int|null $sent_by
 * @property string $status
 * @property CarbonImmutable|null $scheduled_at
 * @property PushRepeat|null $repeat
 * @property CarbonImmutable|null $repeat_from
 * @property CarbonImmutable|null $repeat_until
 * @property int|null $sent_from_id the repeating one this was a "send now" of
 * @property string|null $note
 * @property int $accounts
 * @property int $devices
 * @property int $delivered
 * @property int $failed
 * @property Carbon|null $finished_at
 * @property Carbon|null $created_at
 */
final class PushBroadcast extends BaseModel
{
    /** Waiting for its time. The only status that can still be changed. */
    public const SCHEDULED = 'scheduled';

    public const QUEUED = 'queued';

    public const SENDING = 'sending';

    public const SENT = 'sent';

    public const CANCELLED = 'cancelled';

    /** Its time came and it was not sent; `note` says why. */
    public const SKIPPED = 'skipped';

    protected $guarded = ['id'];

    /** @var array<string, mixed> */
    protected $attributes = ['destination' => 'notifications'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'title' => 'array',
            'body' => 'array',
            'destination' => PushDestination::class,
            'medium' => Medium::class,
            'plan_audience' => PlanAudience::class,
            'scheduled_at' => 'immutable_datetime',
            'repeat' => PushRepeat::class,
            'repeat_from' => 'immutable_datetime',
            'repeat_until' => 'immutable_date',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Grade, $this> */
    public function grade(): BelongsTo
    {
        return $this->belongsTo(Grade::class);
    }

    /** @return BelongsTo<User, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** @return BelongsTo<User, $this> */
    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    /** @return BelongsTo<QuestionGroup, $this> */
    public function questionGroup(): BelongsTo
    {
        return $this->belongsTo(QuestionGroup::class, 'destination_id');
    }

    /** "Daily Quiz", or the question group by name. */
    public function destinationLabel(): string
    {
        return $this->destination === PushDestination::QuestionGroup
            ? 'Group: '.($this->questionGroup->name ?? '(deleted)')
            : $this->destination->label();
    }

    /** "Everyone", "Class 4 · Malayalam", "parent@example.com". */
    public function audienceLabel(): string
    {
        if ($this->user_id !== null) {
            return $this->account->email ?? $this->account->phone ?? 'One account (removed)';
        }

        $parts = array_filter([
            $this->grade_id !== null ? 'Class '.($this->grade->number ?? '?') : null,
            $this->medium?->label(),
            $this->plan_audience?->label(),
        ]);

        return $parts === [] ? 'Everyone' : implode(' · ', $parts);
    }

    /**
     * Whether this is the same announcement as one described by these
     * attributes: the same words, to the same people, opening the same screen,
     * at the same time.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function sameAs(array $attributes): bool
    {
        // Loosely, so that the order the two languages come back in from the
        // JSON column, and one moment in two date objects, do not count.
        foreach ($attributes as $name => $value) {
            if ($this->getAttribute($name) != $value) {
                return false;
            }
        }

        return true;
    }
}
