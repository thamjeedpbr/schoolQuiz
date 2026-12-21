<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\Mcp\McpAuthCode;
use App\Models\Mcp\McpClient;
use App\Models\Mcp\McpConnection;
use App\Services\Mcp\AuthorizeTicket;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\McpTokens;
use App\Services\Mcp\McpUrls;
use App\Services\Mcp\OAuthRedirects;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * OAuth 2.1 authorization server for AI connectors: metadata discovery
 * (RFC 8414 / RFC 9728), dynamic client registration (RFC 7591), the
 * authorization-code flow with PKCE S256, refresh-token rotation and
 * revocation (RFC 7009).
 *
 * The consent screen is an admin-panel page (Admin\McpConnectionController),
 * behind the panel's own session login.
 */
final class OAuthController extends Controller
{
    public const SCOPES = ['admin:read', 'admin:write'];

    public function protectedResource(): JsonResponse
    {
        return response()->json([
            'resource' => McpUrls::resource(),
            'authorization_servers' => [McpUrls::issuer()],
            'scopes_supported' => self::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => (string) config('mcp.server_name'),
        ]);
    }

    public function authorizationServer(): JsonResponse
    {
        $base = McpUrls::issuer();

        return response()->json([
            'issuer' => $base,
            'authorization_endpoint' => $base.'/oauth/authorize',
            'token_endpoint' => $base.'/oauth/token',
            'registration_endpoint' => $base.'/oauth/register',
            'revocation_endpoint' => $base.'/oauth/revoke',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_post', 'client_secret_basic'],
            'scopes_supported' => self::SCOPES,
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function register(Request $request): JsonResponse
    {
        $data = $request->json()->all() ?: $request->all();
        $uris = $data['redirect_uris'] ?? null;

        if (! is_array($uris) || $uris === [] || count($uris) > 10 || ! array_is_list($uris)) {
            return $this->oauthError('invalid_redirect_uri', 'redirect_uris must be a non-empty array.');
        }

        foreach ($uris as $uri) {
            if (! is_string($uri) || ! OAuthRedirects::acceptable($uri)) {
                return $this->oauthError('invalid_redirect_uri', 'Unsupported redirect URI: '.(is_string($uri) ? $uri : '?'));
            }
        }

        $method = $data['token_endpoint_auth_method'] ?? 'none';

        if (! in_array($method, ['none', 'client_secret_post', 'client_secret_basic'], true)) {
            return $this->oauthError('invalid_client_metadata', 'Unsupported token_endpoint_auth_method.');
        }

        foreach ((array) ($data['grant_types'] ?? []) as $grant) {
            if (! in_array($grant, ['authorization_code', 'refresh_token'], true)) {
                return $this->oauthError('invalid_client_metadata', 'Unsupported grant type: '.(is_string($grant) ? $grant : '?'));
            }
        }

        $secret = $method === 'none' ? null : 'sqs_'.Str::random(48);
        $name = trim(is_string($data['client_name'] ?? null) ? $data['client_name'] : '');

        $client = McpClient::query()->create([
            'client_id' => 'sqc_'.Str::random(32),
            'client_secret_hash' => $secret === null ? null : McpTokens::hash($secret),
            'name' => Str::limit($name !== '' ? $name : OAuthRedirects::guessName($uris), 190, ''),
            'redirect_uris' => $uris,
            'client_uri' => $this->safeUrl($data['client_uri'] ?? null),
            'logo_uri' => $this->safeUrl($data['logo_uri'] ?? null),
            'token_endpoint_auth_method' => $method,
            'registration_ip' => $request->ip(),
        ]);

        return response()->json(array_filter([
            'client_id' => $client->client_id,
            'client_secret' => $secret,
            'client_id_issued_at' => $client->created_at?->timestamp,
            'client_secret_expires_at' => $secret === null ? null : 0,
            'client_name' => $client->name,
            'redirect_uris' => $client->redirect_uris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => $method,
            'scope' => implode(' ', self::SCOPES),
        ], fn (mixed $v): bool => $v !== null), 201, ['Cache-Control' => 'no-store']);
    }

    /**
     * GET /oauth/authorize - validate, then hand over to the panel's consent
     * screen. Problems with the client or its redirect are SHOWN, never
     * redirected, so this cannot be used as an open redirect.
     */
    public function authorizeRequest(Request $request): RedirectResponse|Response
    {
        $client = McpClient::query()->where('client_id', (string) $request->query('client_id'))->first();

        if ($client === null) {
            return $this->errorPage('This AI assistant is not registered here. Remove the connector and add it again.');
        }

        $redirectUri = (string) $request->query('redirect_uri', '');

        if ($redirectUri === '' && count($client->redirect_uris) === 1) {
            $redirectUri = $client->redirect_uris[0];
        }

        if (! OAuthRedirects::registered($client, $redirectUri)) {
            return $this->errorPage('The return address this assistant asked for does not match what it registered.');
        }

        $state = $request->query('state');
        $state = is_string($state) ? $state : null;
        $fail = fn (string $error, string $description): RedirectResponse => redirect()->away(
            AuthorizeTicket::withQuery($redirectUri, [
                'error' => $error, 'error_description' => $description, 'state' => $state, 'iss' => McpUrls::issuer(),
            ]),
        );

        if ($request->query('response_type') !== 'code') {
            return $fail('unsupported_response_type', 'Only response_type=code is supported.');
        }

        $challenge = (string) $request->query('code_challenge', '');

        if ($request->query('code_challenge_method', 'plain') !== 'S256' || ! preg_match('/^[A-Za-z0-9_-]{43,128}$/', $challenge)) {
            return $fail('invalid_request', 'PKCE with code_challenge_method=S256 is required.');
        }

        // The client checks `state` comes back byte for byte, so it is never
        // shortened; only absurd sizes are refused.
        if ($state !== null && strlen($state) > 4096) {
            return $fail('invalid_request', 'state is too long.');
        }

        $resource = $request->query('resource');
        $resource = is_string($resource) && $resource !== '' ? $resource : null;

        if ($resource !== null && ! $this->resourceMatches($resource)) {
            return $fail('invalid_target', 'Unknown resource.');
        }

        $scopes = array_filter(explode(' ', (string) $request->query('scope', '')));
        $wantsWrite = $scopes === [] || in_array('admin:write', $scopes, true) || ! in_array('admin:read', $scopes, true);

        $ticket = new AuthorizeTicket($client, $redirectUri, $state, $challenge, $wantsWrite, $resource);

        return redirect()->route('admin.mcp.consent', ['request' => $ticket->seal()]);
    }

    public function token(Request $request): JsonResponse
    {
        $client = $this->authenticateClient($request);

        if ($client instanceof JsonResponse) {
            return $client;
        }

        return match ($request->input('grant_type')) {
            'authorization_code' => $this->exchangeCode($request, $client),
            'refresh_token' => $this->refresh($request, $client),
            default => $this->oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.'),
        };
    }

    private function exchangeCode(Request $request, McpClient $client): JsonResponse
    {
        $code = (string) $request->input('code', '');
        $verifier = (string) $request->input('code_verifier', '');

        if ($code === '' || $verifier === '') {
            return $this->oauthError('invalid_request', 'code and code_verifier are required.');
        }

        return DB::transaction(function () use ($request, $client, $code, $verifier): JsonResponse {
            $auth = McpAuthCode::query()->where('code_hash', McpTokens::hash($code))->lockForUpdate()->first();

            if ($auth === null || $auth->mcp_client_id !== $client->id) {
                return $this->oauthError('invalid_grant', 'Unknown authorization code.');
            }

            if ($auth->used_at !== null || $auth->expires_at->isPast()) {
                return $this->oauthError('invalid_grant', 'The authorization code was already used or has expired.');
            }

            $redirect = $request->input('redirect_uri');

            if ($redirect !== null && $redirect !== $auth->redirect_uri) {
                return $this->oauthError('invalid_grant', 'redirect_uri does not match.');
            }

            $computed = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            if (! hash_equals($auth->code_challenge, $computed)) {
                return $this->oauthError('invalid_grant', 'PKCE verification failed.');
            }

            $auth->forceFill(['used_at' => now()])->save();

            [$access, $accessHash] = McpTokens::make(McpTokens::ACCESS_PREFIX);
            [$refresh, $refreshHash] = McpTokens::make(McpTokens::REFRESH_PREFIX);

            McpConnection::query()->create([
                'user_id' => $auth->user_id,
                'mcp_client_id' => $client->id,
                'name' => $client->name,
                'type' => McpConnection::TYPE_OAUTH,
                'access' => $auth->access,
                'token_prefix' => McpTokens::displayPrefix($access),
                'access_token_hash' => $accessHash,
                'access_expires_at' => now()->addSeconds($this->accessTtl()),
                'refresh_token_hash' => $refreshHash,
                'refresh_expires_at' => now()->addDays((int) config('mcp.refresh_token_ttl_days')),
            ]);

            return $this->tokenResponse($access, $refresh, $auth->access);
        });
    }

    private function refresh(Request $request, McpClient $client): JsonResponse
    {
        $token = (string) $request->input('refresh_token', '');

        if ($token === '') {
            return $this->oauthError('invalid_request', 'refresh_token is required.');
        }

        return DB::transaction(function () use ($client, $token): JsonResponse {
            $hash = McpTokens::hash($token);
            $connection = McpConnection::query()->with('user')->where('refresh_token_hash', $hash)->lockForUpdate()->first();

            if ($connection === null) {
                $this->revokeOnRefreshReuse($hash, $client);

                return $this->oauthError('invalid_grant', 'The refresh token is invalid, expired or revoked.');
            }

            if ($connection->revoked_at !== null || $connection->mcp_client_id !== $client->id
                || $connection->refresh_expires_at === null || $connection->refresh_expires_at->isPast()) {
                return $this->oauthError('invalid_grant', 'The refresh token is invalid, expired or revoked.');
            }

            if (! McpAccess::allows($connection->user)) {
                return $this->oauthError('invalid_grant', 'This user can no longer use AI connectors.');
            }

            [$access, $accessHash] = McpTokens::make(McpTokens::ACCESS_PREFIX);
            [$refresh, $refreshHash] = McpTokens::make(McpTokens::REFRESH_PREFIX);

            $connection->forceFill([
                'token_prefix' => McpTokens::displayPrefix($access),
                'access_token_hash' => $accessHash,
                'access_expires_at' => now()->addSeconds($this->accessTtl()),
                'refresh_token_hash' => $refreshHash,
                'refresh_expires_at' => now()->addDays((int) config('mcp.refresh_token_ttl_days')),
                'previous_refresh_token_hash' => $connection->refresh_token_hash,
                'refresh_rotated_at' => now(),
            ])->save();

            return $this->tokenResponse($access, $refresh, $connection->access);
        });
    }

    /** POST /oauth/revoke - always 200, per RFC 7009. */
    public function revoke(Request $request): JsonResponse
    {
        $token = (string) $request->input('token', '');

        if ($token !== '') {
            $hash = McpTokens::hash($token);

            McpConnection::query()
                ->where(fn ($q) => $q->where('access_token_hash', $hash)->orWhere('refresh_token_hash', $hash))
                ->first()
                ?->revoke();
        }

        return response()->json((object) [], 200, ['Cache-Control' => 'no-store']);
    }

    /**
     * A refresh token that was already rotated away is being used again: it
     * leaked, so the connection is revoked (OAuth 2.1 §4.3.1). A retry inside
     * a short grace window is a client that lost the response, not a thief.
     */
    private function revokeOnRefreshReuse(string $hash, McpClient $client): void
    {
        $old = McpConnection::query()->where('previous_refresh_token_hash', $hash)->lockForUpdate()->first();

        if ($old === null || $old->revoked_at !== null || $old->mcp_client_id !== $client->id) {
            return;
        }

        $grace = (int) config('mcp.refresh_reuse_grace_seconds');

        if ($old->refresh_rotated_at !== null && $old->refresh_rotated_at->gt(now()->subSeconds($grace))) {
            return;
        }

        Log::warning('MCP refresh token reuse: connection revoked', ['connection' => $old->uuid, 'client' => $client->name]);
        $old->revoke();
    }

    private function authenticateClient(Request $request): McpClient|JsonResponse
    {
        $id = $request->input('client_id');
        $secret = $request->input('client_secret');

        if ($request->getUser() !== null) { // HTTP Basic
            $id = urldecode((string) $request->getUser());
            $secret = urldecode((string) $request->getPassword());
        }

        $client = is_string($id) && $id !== '' ? McpClient::query()->where('client_id', $id)->first() : null;

        if ($client === null) {
            return $this->oauthError('invalid_client', 'Unknown client.', 401);
        }

        if ($client->isConfidential() && (! is_string($secret) || ! hash_equals((string) $client->client_secret_hash, McpTokens::hash($secret)))) {
            return $this->oauthError('invalid_client', 'Client authentication failed.', 401);
        }

        return $client;
    }

    private function tokenResponse(string $access, string $refresh, string $mode): JsonResponse
    {
        return response()->json([
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $this->accessTtl(),
            'refresh_token' => $refresh,
            'scope' => $mode === McpConnection::ACCESS_WRITE ? 'admin:read admin:write' : 'admin:read',
        ], 200, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function accessTtl(): int
    {
        return max(300, (int) config('mcp.access_token_ttl'));
    }

    private function oauthError(string $error, string $description, int $status = 400): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status, ['Cache-Control' => 'no-store']);
    }

    private function errorPage(string $message): Response
    {
        return response()->view('admin.mcp.error', ['message' => $message], 400);
    }

    private function resourceMatches(string $resource): bool
    {
        $norm = fn (string $u): string => rtrim(strtolower($u), '/');

        return in_array($norm($resource), [$norm(McpUrls::resource()), $norm(McpUrls::base())], true);
    }

    private function safeUrl(mixed $url): ?string
    {
        return is_string($url) && preg_match('#^https://#i', $url) && strlen($url) <= 500 ? $url : null;
    }
}
