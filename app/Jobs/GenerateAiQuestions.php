<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Enums\AiBatchStatus;
use App\Models\AiGenerationBatch;
use App\Services\Ai\QuestionGenerator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/**
 * Runs one generation batch in the background while the batch page polls.
 *
 * The requested count is split into chunks of config('quiz.ai.chunk_size')
 * questions per API call - one giant call for 50 questions times out and
 * truncates; ten small ones do not. A chunk that fails is logged and skipped,
 * and the batch ends `partially_failed` so the reviewer still gets everything
 * that survived.
 *
 * One try only: a retry would spend the same tokens again, and the honest
 * recovery from a failed batch is a human clicking Generate on a new one.
 */
final class GenerateAiQuestions implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 900;

    public function __construct(public readonly int $batchId) {}

    public function handle(QuestionGenerator $generator): void
    {
        $batch = AiGenerationBatch::query()->with('model')->findOrFail($this->batchId);

        // A stale queue can replay a job for a batch someone already dealt with.
        if ($batch->status !== AiBatchStatus::Pending) {
            return;
        }

        $batch->forceFill(['status' => AiBatchStatus::Generating])->save();

        $drafts = [];
        $promptTokens = $completionTokens = 0;
        $failures = [];
        $chunkSize = max(1, (int) config('quiz.ai.chunk_size'));

        for ($done = 0; $done < $batch->count; $done += $chunkSize) {
            $ask = min($chunkSize, $batch->count - $done);

            try {
                $chunk = $generator->generate($batch, $ask, $done + 1);

                $drafts = [...$drafts, ...$chunk['drafts']];
                $promptTokens += $chunk['prompt_tokens'];
                $completionTokens += $chunk['completion_tokens'];
            } catch (\Throwable $e) {
                Log::warning('AI generation chunk failed', [
                    'batch' => $batch->id,
                    'error' => $e->getMessage(),
                ]);
                $failures[] = $e->getMessage();
            }
        }

        $batch->forceFill([
            'status' => match (true) {
                $drafts === [] => AiBatchStatus::Failed,
                $failures !== [] => AiBatchStatus::PartiallyFailed,
                default => AiBatchStatus::Ready,
            },
            'drafts' => $drafts,
            'error' => $failures === [] ? null : implode("\n", array_unique($failures)),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
        ])->save();

        $batch->model->forceFill([
            'last_used_at' => now(),
            'last_error' => $drafts === [] && $failures !== []
                ? mb_substr($failures[0], 0, 500)
                : null,
        ])->save();
    }

    /** The batch page polls forever unless a crash lands the batch in `failed`. */
    public function failed(?\Throwable $exception): void
    {
        AiGenerationBatch::query()
            ->whereKey($this->batchId)
            ->whereIn('status', [AiBatchStatus::Pending, AiBatchStatus::Generating])
            ->update([
                'status' => AiBatchStatus::Failed,
                'error' => mb_substr($exception?->getMessage() ?? 'The generation job crashed.', 0, 2000),
            ]);
    }
}
