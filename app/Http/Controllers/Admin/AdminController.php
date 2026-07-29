<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * Base for every admin screen.
 *
 * The panel is server-rendered Blade with session auth - deliberately separate
 * from the token-authenticated student API, which shares none of these routes.
 */
abstract class AdminController extends Controller
{
    /**
     * Render an admin view inside the panel layout.
     *
     * @param  array<string, mixed>  $data
     */
    protected function view(string $name, array $data = []): View
    {
        return view("admin.{$name}", $data);
    }

    /**
     * Redirect back to a listing with a success flash.
     *
     * @param  array<int|string, mixed>  $parameters
     */
    protected function done(string $route, string $message, array $parameters = []): RedirectResponse
    {
        return redirect()->route($route, $parameters)->with('status', $message);
    }
}
