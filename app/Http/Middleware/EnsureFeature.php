<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Feature;
use App\Models\User;
use App\Support\CurrentStudent;
use App\Support\CurrentSubscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware('feature:daily_quiz')` - refuse with FEATURE_LOCKED unless the
 * student's plan includes it.
 *
 * For routes that are one feature whatever they are asked. The feed is several
 * features behind one URL, so it decides in its controller instead.
 */
final class EnsureFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        if ($request->user() instanceof User) {
            // The plan is the student's: an account-level token has none, and
            // is held to the free tier like a lapsed child.
            CurrentSubscription::assert(CurrentStudent::tryFrom($request), Feature::from($feature));
        }

        return $next($request);
    }
}
