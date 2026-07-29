<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\UserStatus;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Session login for the admin panel.
 *
 * Separate from the student API, which uses Sanctum tokens: an admin signs in with
 * a browser session and never receives a token.
 */
final class AuthController extends AdminController
{
    private const ADMIN_ROLES = ['admin', 'super_admin', 'content_editor'];

    public function showLogin(): View|RedirectResponse
    {
        if (Auth::check() && Auth::user()->hasAnyRole(self::ADMIN_ROLES)) {
            return redirect()->route('admin.dashboard');
        }

        return view('admin.auth.login');
    }

    public function login(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'string'],
            'password' => ['required', 'string'],
        ]);

        $user = User::findByLogin($credentials['email']);

        // One message for every failure - it must not reveal whether an account
        // exists, or whether an existing account happens to lack admin access.
        $failed = fn (): never => throw ValidationException::withMessages([
            'email' => 'These credentials do not match our records.',
        ]);

        if ($user === null
            || ! Auth::validate(['email' => $user->email, 'password' => $credentials['password']])
            || ! $user->hasAnyRole(self::ADMIN_ROLES)
            || $user->status !== UserStatus::Active) {
            $failed();
        }

        Auth::login($user, remember: $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended(route('admin.dashboard'));
    }

    public function logout(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('admin.login');
    }
}
