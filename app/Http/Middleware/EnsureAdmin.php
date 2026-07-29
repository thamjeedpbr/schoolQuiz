<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the Blade admin panel.
 *
 * Students authenticate with API tokens and never touch these routes; the panel
 * uses the session guard and only admins and content editors get in.
 */
final class EnsureAdmin
{
    private const ROLES = ['admin', 'super_admin', 'content_editor'];

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->route('admin.login');
        }

        abort_unless($user->hasAnyRole(self::ROLES), 403, 'This area is for administrators.');

        return $next($request);
    }
}
