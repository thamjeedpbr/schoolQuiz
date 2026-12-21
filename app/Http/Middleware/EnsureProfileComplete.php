<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Exceptions\ProfileIncompleteException;
use App\Models\User;
use App\Support\AppSettings;
use App\Support\CurrentStudent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `->middleware('profile.complete')` - refuse with PROFILE_INCOMPLETE while the
 * account lacks a WhatsApp number, or the acting student a gender or a school.
 *
 * Off until an administrator switches it on (System → Settings), because an app
 * build without a "Complete your profile" screen would leave those families
 * with no way forward. What may still be reached while incomplete - `auth/me`,
 * `PATCH auth/me`, `PATCH students/{id}`, the catalogue, the help desk - simply
 * does not carry this middleware.
 */
final class EnsureProfileComplete
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User && AppSettings::requireCompleteProfile()) {
            $account = blank($user->phone) ? ['phone'] : [];
            $student = CurrentStudent::tryFrom($request)?->missingProfile() ?? [];

            if ($account !== [] || $student !== []) {
                throw new ProfileIncompleteException($account, $student);
            }
        }

        return $next($request);
    }
}
