<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Models\User;
use App\Notifications\Announcement;
use App\Services\Push\PushAudience;
use App\Services\Push\PushMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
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
        // Claimed in one statement, so two workers holding the same job cannot
        // both send it.
        $claimed = PushBroadcast::query()
            ->whereKey($this->broadcastId)
            ->where('status', PushBroadcast::QUEUED)
            ->update(['status' => PushBroadcast::SENDING]);

        if ($claimed !== 1) {
            return;
        }

        $broadcast = PushBroadcast::query()->findOrFail($this->broadcastId);

        $morph = (new User)->getMorphClass();
        $batch = max(1, (int) config('quiz.push.batch_size'));
        $accounts = 0;
        $devices = 0;

        PushAudience::accounts($broadcast)->select('users.id')->chunkById($batch, function ($users) use (
            $broadcast, $morph, $batch, &$accounts, &$devices,
        ): void {
            /** @var list<int> $ids */
            $ids = $users->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
            $children = PushAudience::children($broadcast, $ids);
            $now = now();
            $rows = [];
            $own = [];

            foreach ($ids as $id) {
                $payload = Announcement::payload($broadcast, $children[$id] ?? null);
                $rowId = (string) Str::uuid();

                $rows[] = [
                    'id' => $rowId,
                    'type' => Announcement::class,
                    'notifiable_type' => $morph,
                    'notifiable_id' => $id,
                    'data' => (string) json_encode($payload, JSON_UNESCAPED_UNICODE),
                    'read_at' => null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                $own[$id] = ['data' => PushMessage::data($payload, $rowId)];
            }

            DB::table('notifications')->insert($rows);

            $deviceIds = DeviceToken::query()
                ->whereIn('user_id', $ids)
                ->whereIn('platform', config('quiz.push.platforms'))
                ->pluck('user_id', 'id');

            foreach ($deviceIds->chunk($batch) as $chunk) {
                SendPushNotification::dispatch(
                    $chunk->keys()->map(fn ($id): int => (int) $id)->all(),
                    $broadcast->title,
                    $broadcast->body,
                    [],
                    $broadcast->id,
                    accounts: array_intersect_key($own, array_flip($chunk->unique()->all())),
                );
            }

            $accounts += count($ids);
            $devices += $deviceIds->count();
        }, 'users.id', 'id');

        $broadcast->update([
            'status' => PushBroadcast::SENT,
            'accounts' => $accounts,
            'devices' => $devices,
            'finished_at' => now(),
        ]);
    }
}
