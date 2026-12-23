<?php

declare(strict_types=1);

namespace App\Providers;

use App\Support\CurrentStudent;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

/**
 * Rate limits, defined in one place.
 *
 * Named limiters rather than inline `throttle:60,1` strings, so the numbers live
 * somewhere a person can find and reason about them.
 *
 * Limits key off the STUDENT where there is one, not the account: a parent with
 * three children answering on one tablet is legitimate traffic, and keying on the
 * account would throttle the third child for the first two's activity.
 */
final class RateLimitServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // Credential guessing. Keyed on the login being attempted as well as the IP,
        // so one attacker cannot lock every account behind a shared NAT.
        RateLimiter::for('auth', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($request->ip().'|'.mb_strtolower((string) $request->input('login', $request->input('email')))));

        // "Is this number registered?", asked as the sign-up number is typed. Its own
        // small allowance: enough for typing mistakes, slow for walking through numbers.
        RateLimiter::for('phone-check', fn (Request $request): Limit => Limit::perMinute(15)
            ->by($request->ip()));

        // Answering. Generous for a fast student, far below what a script would do.
        RateLimiter::for('answers', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($this->actorKey($request)));

        // Serving questions. Slightly higher than answers, because the app may
        // re-fetch after an expired serve.
        RateLimiter::for('feed', fn (Request $request): Limit => Limit::perMinute(90)
            ->by($this->actorKey($request)));

        // Help desk messages, each of which may carry screenshots. Enough for a
        // real conversation; not enough to fill the disk.
        RateLimiter::for('support', fn (Request $request): Limit => Limit::perMinute(10)
            ->by($this->actorKey($request)));

        // Everything else a signed-in student does.
        RateLimiter::for('api', fn (Request $request): Limit => Limit::perMinute(120)
            ->by($this->actorKey($request)));

        // Unauthenticated lookups - the school dropdown is the one that gets hammered.
        RateLimiter::for('public', fn (Request $request): Limit => Limit::perMinute(60)
            ->by($request->ip()));
    }

    /** The student when the token names one, otherwise the account, otherwise the IP. */
    private function actorKey(Request $request): string
    {
        $student = CurrentStudent::tryFrom($request);

        if ($student !== null) {
            return "student:{$student->id}";
        }

        $user = $request->user();

        return $user === null ? "ip:{$request->ip()}" : "user:{$user->id}";
    }
}
