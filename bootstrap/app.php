<?php

use App\Exceptions\ApiExceptionRenderer;
use App\Http\Middleware\AuthenticateMcp;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\EnsureFeature;
use App\Http\Middleware\EnsureProfileComplete;
use App\Http\Middleware\RememberDevice;
use App\Http\Middleware\ResolveLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        // AI connectors: MCP server + OAuth at the site root (/mcp, /oauth/*,
        // /.well-known/*). Bearer tokens, no session - see routes/mcp.php.
        then: function (): void {
            Route::middleware(SubstituteBindings::class)->group(base_path('routes/mcp.php'));

            // WhatsApp forms, forwarded by QuikPair - see routes/whatsapp.php.
            Route::group([], base_path('routes/whatsapp.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->api(append: [
            ResolveLocale::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'admin' => EnsureAdmin::class,
            'feature' => EnsureFeature::class,
            'profile.complete' => EnsureProfileComplete::class,
            'remember.device' => RememberDevice::class,
            'mcp.auth' => AuthenticateMcp::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('admin.login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*'),
        );

        // Every API exception goes through the single error envelope.
        $exceptions->render(new ApiExceptionRenderer);
    })->create();
