<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Locale;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the application locale for the request from Accept-Language / the user's
 * medium_preference, so API Resources resolve translatable content consistently.
 */
final class ResolveLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        app()->setLocale(Locale::current());

        return $next($request);
    }
}
