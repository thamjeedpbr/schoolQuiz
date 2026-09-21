<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Feature;
use App\Models\User;
use App\Support\CurrentSubscription;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware('feature:daily_quiz')` - refuse with FEATURE_LOCKED unless the
 * account's plan includes it.
 *
 * For routes that are one feature whatever they are asked. The feed is several
 * features behind one URL, so it decides in its controller instead.
 */
final class EnsureFeature
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            CurrentSubscription::assert($user, Feature::from($feature));
        }

        return $next($request);
    }
}
