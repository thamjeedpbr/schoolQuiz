<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\DeviceToken;
use App\Models\PushBroadcast;
use App\Services\Push\FcmClient;
use App\Services\Push\PushException;
use App\Services\Push\PushMessage;
use App\Services\Push\PushOutcome;
use App\Support\PushCredentials;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Pushes one notification to a batch of devices through FCM.
 *
 * Queued so that an answer which earns a badge does not wait on Google, and so
 * that an announcement to every family is worked through in batches.
 *
 * Devices FCM says are dead are deleted - the app re-registers on its next
 * launch if it is still installed. Devices FCM asks us to try again later get
 * a fresh job of their own; the ones that went through are never sent twice.
 */
final class SendPushNotification implements ShouldQueue
{
    use Queueable;

    /**
     * What differs from one account to the next, by account id: the inbox row's
     * id and the children it is about, and a text of its own where it names them.
     *
     * Not promoted, so that a job queued before these existed still wakes up
     * with a value in them.
     *
     * @var array<int, array{title?: array<string, string|null>, body?: array<string, string|null>, data?: array<string, string>}>
     */
    public array $accounts = [];

    /** When it stops being worth showing (unix time). Null: whenever the phone is next on. */
    public ?int $expiresAt = null;

    /**
     * @param  list<int>  $deviceIds
     * @param  array<string, string|null>  $title
     * @param  array<string, string|null>  $body
     * @param  array<string, string>  $data
     * @param  array<int, array{title?: array<string, string|null>, body?: array<string, string|null>, data?: array<string, string>}>  $accounts
     */
    public function __construct(
        public array $deviceIds,
        public array $title,
        public array $body,
        public array $data = [],
        public ?int $broadcastId = null,
        public int $attempt = 1,
        array $accounts = [],
        ?int $expiresAt = null,
    ) {
        $this->accounts = $accounts;
        $this->expiresAt = $expiresAt;
        $this->onQueue(config('quiz.push.queue'));
    }

    public function handle(FcmClient $fcm): void
    {
        // Disconnected, or gone stale, while this waited in the queue.
        if (! PushCredentials::ready() || ($this->expiresAt !== null && $this->expiresAt <= now()->getTimestamp())) {
            $this->count(0, count($this->deviceIds));

            return;
        }

        $devices = DeviceToken::query()
            ->whereKey($this->deviceIds)
            ->whereIn('platform', config('quiz.push.platforms'))
            ->get();

        $messages = [];

        foreach ($devices as $device) {
            $own = $this->accounts[(int) $device->user_id] ?? [];

            $messages[$device->id] = PushMessage::for(
                $device,
                $own['title'] ?? $this->title,
                $own['body'] ?? $this->body,
                [...$this->data, ...($own['data'] ?? [])],
                $this->expiresAt === null ? null : $this->expiresAt - now()->getTimestamp(),
            );
        }

        try {
            $outcomes = $fcm->sendMany($messages);
        } catch (PushException $e) {
            Log::warning('[push] '.$e->getMessage());
            $this->count(0, count($this->deviceIds));

            return;
        }

        $byOutcome = [];

        foreach ($outcomes as $deviceId => $outcome) {
            $byOutcome[$outcome->value][] = $deviceId;
        }

        $sent = $byOutcome[PushOutcome::Sent->value] ?? [];
        $invalid = $byOutcome[PushOutcome::Invalid->value] ?? [];
        $retry = $byOutcome[PushOutcome::Retry->value] ?? [];
        $failed = count($byOutcome[PushOutcome::Failed->value] ?? [])
            // Devices gone (or moved off android/web) since this was queued.
            + count($this->deviceIds) - count($messages);

        if ($sent !== []) {
            DeviceToken::query()->whereKey($sent)->update(['last_push_at' => now()]);
        }

        if ($invalid !== []) {
            DeviceToken::query()->whereKey($invalid)->delete();
        }

        if ($retry !== [] && $this->attempt < (int) config('quiz.push.tries')) {
            $delays = (array) config('quiz.push.retry_after_seconds');
            $delay = (int) ($delays[$this->attempt - 1] ?? end($delays) ?: 60);

            self::dispatch($retry, $this->title, $this->body, $this->data, $this->broadcastId, $this->attempt + 1, $this->accounts, $this->expiresAt)
                ->delay(now()->addSeconds($delay));
        } else {
            $failed += count($retry);
        }

        $this->count(count($sent), $failed + count($invalid));
    }

    private function count(int $delivered, int $failed): void
    {
        if ($this->broadcastId === null || ($delivered === 0 && $failed === 0)) {
            return;
        }

        PushBroadcast::query()->whereKey($this->broadcastId)->incrementEach([
            'delivered' => $delivered,
            'failed' => $failed,
        ]);
    }
}
