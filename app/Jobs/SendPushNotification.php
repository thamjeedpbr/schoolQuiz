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
     * @param  list<int>  $deviceIds
     * @param  array<string, string|null>  $title
     * @param  array<string, string|null>  $body
     * @param  array<string, string>  $data
     */
    public function __construct(
        public array $deviceIds,
        public array $title,
        public array $body,
        public array $data = [],
        public ?int $broadcastId = null,
        public int $attempt = 1,
    ) {
        $this->onQueue(config('quiz.push.queue'));
    }

    public function handle(FcmClient $fcm): void
    {
        // Disconnected while this waited in the queue.
        if (! PushCredentials::ready()) {
            $this->count(0, count($this->deviceIds));

            return;
        }

        $devices = DeviceToken::query()
            ->whereKey($this->deviceIds)
            ->whereIn('platform', config('quiz.push.platforms'))
            ->get();

        $messages = [];

        foreach ($devices as $device) {
            $messages[$device->id] = PushMessage::for($device, $this->title, $this->body, $this->data);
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

            self::dispatch($retry, $this->title, $this->body, $this->data, $this->broadcastId, $this->attempt + 1)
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
