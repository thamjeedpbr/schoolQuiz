<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\StudentAccessToken;
use App\Support\ClientDevice;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps each signed-in device's details current, for the admin student page.
 *
 * On every request rather than at sign-in only: a family stays signed in for
 * months, through app updates and phone updates. It writes only when something
 * changed.
 */
final class RememberDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();

        // Before the request runs, not after: signing out deletes this token, and
        // saving a deleted model would insert it again.
        if ($token instanceof StudentAccessToken) {
            $token->rememberDevice(ClientDevice::fromRequest($request, $token->name), $request);
        }

        return $next($request);
    }
}
