<?php

declare(strict_types=1);

use App\Http\Controllers\Mcp\McpController;
use App\Http\Controllers\Mcp\OAuthController;
use App\Http\Controllers\Mcp\UploadController;
use App\Services\Mcp\UploadLinks;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| AI connectors - remote MCP server + its OAuth 2.1 authorization server
|--------------------------------------------------------------------------
| The admin panel, reachable from Claude / ChatGPT. Loaded at the site root
| (not under /api) because MCP clients look for /.well-known/* at the root of
| the server's origin. No session and no CSRF: every call carries a bearer
| token, and the one human step (consent) is an ordinary admin-panel page.
| See docs/ai-connectors.md.
*/

// Discovery (RFC 9728 protected resource, RFC 8414 authorization server).
Route::get('.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource']);
Route::get('.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer']);
Route::get('.well-known/oauth-authorization-server/mcp', [OAuthController::class, 'authorizationServer']);

Route::post('oauth/register', [OAuthController::class, 'register'])->middleware('throttle:20,1')->name('mcp.oauth.register');
Route::get('oauth/authorize', [OAuthController::class, 'authorizeRequest'])->middleware('throttle:60,1')->name('mcp.oauth.authorize');
Route::post('oauth/token', [OAuthController::class, 'token'])->middleware('throttle:60,1')->name('mcp.oauth.token');
Route::post('oauth/revoke', [OAuthController::class, 'revoke'])->middleware('throttle:60,1')->name('mcp.oauth.revoke');

// get_upload_link's page: the signed, expiring URL is the credential.
Route::match(['get', 'post'], 'mcp/upload/{target}/{id}', UploadController::class)
    ->whereIn('target', UploadLinks::TARGETS)
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:30,1'])
    ->name('mcp.upload');

// The MCP endpoint (Streamable HTTP).
Route::post('mcp', [McpController::class, 'handle'])->middleware(['mcp.auth', 'throttle:180,1'])->name('mcp');
Route::get('mcp', [McpController::class, 'stream']);
Route::delete('mcp', [McpController::class, 'stream']);
