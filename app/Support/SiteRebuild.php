<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Asks the public website to rebuild.
 *
 * The landing page is pre-rendered, so the prices in its HTML are the ones the
 * API had at build time. The browser swaps in the live list, but a crawler and
 * a parent with JavaScript off read the HTML - so a plan or price saved in the
 * admin panel calls the site's deploy hook (`SITE_REBUILD_HOOK_URL`, e.g. a
 * Cloudflare deploy hook) and the next build carries the new figures.
 *
 * Once per request, after the transaction commits and after the response has
 * gone: an admin saving a plan with three prices starts one build, a rolled
 * back save starts none, and nobody waits on Cloudflare to see "Plan updated".
 * No hook configured means nothing happens - every local machine and test.
 *
 * Scoped in the container (AppServiceProvider), so "already asked" lives for
 * one request or one queued job. A static flag outlived a rolled-back save -
 * whose callback never ran to clear it - and silenced every later save in a
 * long-running worker.
 */
final class SiteRebuild
{
    private bool $pending = false;

    public static function request(): void
    {
        app(self::class)->schedule();
    }

    public function schedule(): void
    {
        if ($this->pending || blank(config('services.site.rebuild_hook_url'))) {
            return;
        }

        $this->pending = true;

        DB::afterCommit(fn () => AfterResponse::run(function (): void {
            $this->pending = false;
            self::send();
        }));
    }

    /** One POST. A failure is logged, never thrown - the admin's save stands. */
    private static function send(): void
    {
        $url = (string) config('services.site.rebuild_hook_url');

        try {
            $response = Http::timeout(10)->acceptJson()->post($url);

            if ($response->failed()) {
                Log::warning('Site rebuild hook refused', ['status' => $response->status()]);
            }
        } catch (Throwable $e) {
            Log::warning('Site rebuild hook unreachable', ['error' => $e->getMessage()]);
        }
    }
}
