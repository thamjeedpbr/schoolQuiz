<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\Mcp\McpConnection;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\McpTokens;
use App\Services\Mcp\McpUrls;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bearer auth for /mcp with an AI-connector token (OAuth or personal).
 *
 * On failure answers 401 with the WWW-Authenticate header MCP clients use to
 * discover the OAuth server (RFC 9728) - that is what starts "sign in" in
 * Claude and ChatGPT. The user is re-checked on every call, so taking away
 * someone's panel role cuts off their assistant at once.
 */
final class AuthenticateMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! (bool) config('mcp.enabled')) {
            return $this->fail(503, -32003, 'AI connectors are switched off on this server.');
        }

        $token = $request->bearerToken();

        if ($token === null || ! str_starts_with($token, McpTokens::ACCESS_PREFIX)) {
            return $this->unauthorized($token === null ? null : 'invalid_token');
        }

        $connection = McpConnection::query()
            ->with('user')
            ->where('access_token_hash', McpTokens::hash($token))
            ->whereNull('revoked_at')
            ->first();

        if ($connection === null || ($connection->access_expires_at?->isPast() ?? false)) {
            return $this->unauthorized('invalid_token', 'The access token is expired or revoked.');
        }

        [$allowed, $reason] = McpAccess::check($connection->user);

        if (! $allowed || $connection->user === null) {
            return $this->fail(403, -32003, (string) $reason);
        }

        // A cheap "last seen" that writes at most once a minute per connection.
        if ($connection->last_used_at === null || $connection->last_used_at->lt(now()->subMinute())) {
            McpConnection::query()->whereKey($connection->id)->update([
                'last_used_at' => now(),
                'last_ip' => $request->ip(),
                'last_user_agent' => substr((string) $request->userAgent(), 0, 300),
            ]);
        }

        $user = $connection->user;
        $request->setUserResolver(fn () => $user);
        $request->attributes->set('mcp_connection', $connection);

        return $next($request);
    }

    private function unauthorized(?string $error = null, ?string $description = null): Response
    {
        $header = 'Bearer realm="schoolquiz", resource_metadata="'.McpUrls::protectedResourceMetadata().'"';

        if ($error !== null) {
            $header .= ', error="'.$error.'"';

            if ($description !== null) {
                $header .= ', error_description="'.$description.'"';
            }
        }

        return $this->fail(401, -32001, $description ?? 'Sign in to the School Quiz admin panel to use this connector.', ['WWW-Authenticate' => $header]);
    }

    /** @param  array<string, string>  $headers */
    private function fail(int $status, int $code, string $message, array $headers = []): Response
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => null,
            'error' => ['code' => $code, 'message' => $message],
        ], $status, $headers);
    }
}
