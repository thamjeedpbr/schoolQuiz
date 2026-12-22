<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\UserStatus;
use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Notifications\Announcement;
use App\Services\Push\PushMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Fans one announcement out: an inbox row for every account in the audience,
 * and a SendPushNotification job per batch of their Android and web devices.
 *
 * Inbox rows are inserted in bulk rather than through notify() - an
 * announcement to every family is tens of thousands of rows.
 */
final class DeliverPushBroadcast implements ShouldQueue
{
    use Queueable;

    /** Not retried: a second run would put the announcement in every inbox twice. */
    public int $tries = 1;

    public function __construct(public int $broadcastId)
    {
        $this->onQueue(config('quiz.push.queue'));
    }

    public function handle(): void
    {
        $broadcast = PushBroadcast::query()->find($this->broadcastId);

        if ($broadcast === null || $broadcast->status !== PushBroadcast::QUEUED) {
            return;
        }

        $broadcast->update(['status' => PushBroadcast::SENDING]);

        $payload = Announcement::payload($broadcast);
        $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE);
        $data = PushMessage::data($payload, null);
        $morph = (new User)->getMorphClass();
        $batch = max(1, (int) config('quiz.push.batch_size'));
        $accounts = 0;
        $devices = 0;

        self::audience($broadcast)->select('users.id')->chunkById($batch, function ($users) use (
            $broadcast, $json, $data, $morph, $batch, &$accounts, &$devices,
        ): void {
            $ids = $users->pluck('id')->all();
            $now = now();

            DB::table('notifications')->insert(array_map(fn (int $id): array => [
                'id' => (string) Str::uuid(),
                'type' => Announcement::class,
                'notifiable_type' => $morph,
                'notifiable_id' => $id,
                'data' => $json,
                'read_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $ids));

            $deviceIds = DeviceToken::query()
                ->whereIn('user_id', $ids)
                ->whereIn('platform', config('quiz.push.platforms'))
                ->pluck('id')
                ->map(fn ($id): int => (int) $id)
                ->all();

            foreach (array_chunk($deviceIds, $batch) as $chunk) {
                SendPushNotification::dispatch($chunk, $broadcast->title, $broadcast->body, $data, $broadcast->id);
            }

            $accounts += count($ids);
            $devices += count($deviceIds);
        }, 'users.id', 'id');

        $broadcast->update([
            'status' => PushBroadcast::SENT,
            'accounts' => $accounts,
            'devices' => $devices,
            'finished_at' => now(),
        ]);
    }

    /**
     * Families, not staff: an account with a child on it. A class or medium
     * narrows to accounts with a child in that class or medium.
     *
     * @return Builder<User>
     */
    public static function audience(PushBroadcast $broadcast): Builder
    {
        if ($broadcast->user_id !== null) {
            return User::query()->whereKey($broadcast->user_id);
        }

        return User::query()
            ->where('status', UserStatus::Active)
            ->whereHas('students', fn (Builder $q) => $q
                ->when($broadcast->grade_id !== null, fn (Builder $q) => $q->where('grade_id', $broadcast->grade_id))
                ->when($broadcast->medium !== null, fn (Builder $q) => $q->where('medium_preference', $broadcast->medium)));
    }
}
