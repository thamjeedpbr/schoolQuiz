<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Models\Mcp\McpAuthCode;
use App\Models\Mcp\McpConnection;
use App\Models\Mcp\McpToolCall;
use App\Models\User;
use App\Services\Mcp\AuthorizeTicket;
use App\Services\Mcp\McpAccess;
use App\Services\Mcp\McpTokens;
use App\Services\Mcp\McpUrls;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * System -> AI connectors: connect Claude / ChatGPT to the panel, see what each
 * connected assistant did, and cut one off.
 *
 * Also the OAuth consent screen: /oauth/authorize validates the assistant's
 * request and sends the browser here, where the admin is already signed in to
 * the panel and says Allow or Deny.
 *
 * Every panel user sees and revokes their own connections; administrators
 * (manage-settings) see and revoke everybody's.
 */
final class McpConnectionController extends AdminController
{
    public function index(Request $request): View
    {
        /** @var User $user */
        $user = $request->user();
        $all = $user->can('manage-settings');

        $connections = McpConnection::query()
            ->with(['user:id,name', 'client:id,name'])
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->whereNull('revoked_at')
            ->latest('id')
            ->get();

        $activity = McpToolCall::query()
            ->with('connection:id,name,user_id', 'connection.user:id,name')
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->latest('id')
            ->limit(30)
            ->get();

        return $this->view('mcp.index', [
            'connections' => $connections,
            'activity' => $activity,
            'seesEveryone' => $all,
            'mcpUrl' => McpUrls::resource(),
            'enabled' => (bool) config('mcp.enabled'),
            'tokenDays' => (array) config('mcp.personal_token_days'),
            'newToken' => $request->session()->get('mcp_new_token'),
        ]);
    }

    /** A personal token for clients without OAuth (Claude Code, scripts). Shown once. */
    public function storeToken(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        [$allowed, $reason] = McpAccess::check($user);
        abort_unless($allowed, 403, (string) $reason);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'access' => ['required', Rule::in([McpConnection::ACCESS_READ, McpConnection::ACCESS_WRITE])],
            'days' => ['required', 'integer', Rule::in((array) config('mcp.personal_token_days'))],
        ]);

        [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

        McpConnection::query()->create([
            'user_id' => $user->id,
            'name' => $data['name'],
            'type' => McpConnection::TYPE_TOKEN,
            'access' => $data['access'],
            'token_prefix' => McpTokens::displayPrefix($token),
            'access_token_hash' => $hash,
            'access_expires_at' => now()->addDays((int) $data['days']),
        ]);

        return redirect()->route('admin.mcp.index')
            ->with('mcp_new_token', $token)
            ->with('status', 'Token created. Copy it now - it will not be shown again.');
    }

    public function destroy(Request $request, McpConnection $connection): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        abort_unless($connection->user_id === $user->id || $user->can('manage-settings'), 403);

        $connection->revoke($user->id);

        return $this->done('admin.mcp.index', "Disconnected \"{$connection->name}\". It can no longer use the panel.");
    }

    public function consent(Request $request): View
    {
        $ticket = AuthorizeTicket::open((string) $request->query('request'));
        [$allowed, $reason] = McpAccess::check($request->user());

        return $this->view('mcp.consent', [
            'ticket' => $ticket,
            'sealed' => (string) $request->query('request'),
            'allowed' => $allowed,
            'reason' => $reason,
        ]);
    }

    public function approve(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'request' => ['required', 'string'],
            'access' => ['required', Rule::in([McpConnection::ACCESS_READ, McpConnection::ACCESS_WRITE])],
        ]);

        $ticket = AuthorizeTicket::open($data['request']);

        if ($ticket === null) {
            return $this->expired();
        }

        /** @var User $user */
        $user = $request->user();
        [$allowed, $reason] = McpAccess::check($user);
        abort_unless($allowed, 403, (string) $reason);

        [$code, $hash] = McpTokens::make(McpTokens::CODE_PREFIX);

        McpAuthCode::query()->create([
            'code_hash' => $hash,
            'mcp_client_id' => $ticket->client->id,
            'user_id' => $user->id,
            'redirect_uri' => $ticket->redirectUri,
            'code_challenge' => $ticket->codeChallenge,
            // An assistant that asked only to read gets read, whatever was posted.
            'access' => $ticket->wantsWrite ? $data['access'] : McpConnection::ACCESS_READ,
            'resource' => $ticket->resource,
            'expires_at' => now()->addSeconds((int) config('mcp.auth_code_ttl')),
        ]);

        return redirect()->away($ticket->redirectWith(['code' => $code]));
    }

    public function deny(Request $request): RedirectResponse
    {
        $ticket = AuthorizeTicket::open((string) $request->input('request'));

        if ($ticket === null) {
            return $this->expired();
        }

        return redirect()->away($ticket->redirectWith([
            'error' => 'access_denied',
            'error_description' => 'The user declined.',
        ]));
    }

    private function expired(): RedirectResponse
    {
        return redirect()->route('admin.mcp.index')
            ->with('error', 'That sign-in link has expired. Start connecting again from your AI assistant.');
    }
}
