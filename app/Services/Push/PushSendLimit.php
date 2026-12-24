<?php

declare(strict_types=1);

namespace App\Services\Push;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * How many announcements one administrator may create or send in a minute. One
 * count for the panel and the AI connector together, so neither is a way round
 * the other.
 */
final class PushSendLimit
{
    public static function hit(User $user): void
    {
        $key = "push-send:{$user->id}";

        if (RateLimiter::tooManyAttempts($key, (int) config('quiz.push.sends_per_minute'))) {
            throw ValidationException::withMessages([
                'broadcast' => 'Too many notifications in a minute. Wait '.RateLimiter::availableIn($key).' seconds and try again.',
            ]);
        }

        RateLimiter::hit($key, 60);
    }
}
