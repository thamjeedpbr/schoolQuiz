<?php

declare(strict_types=1);

namespace App\Support;

use Closure;

/**
 * Work that should not hold up the response: run once the response has gone,
 * in the same process - no queue worker needed.
 *
 * Outside an HTTP request (a console command, a queue job, the tests) there is no
 * response to wait for, and "after the response" may be never, so it runs at once.
 */
final class AfterResponse
{
    public static function run(Closure $work): void
    {
        if (app()->runningInConsole()) {
            $work();

            return;
        }

        app()->terminating($work);
    }
}
