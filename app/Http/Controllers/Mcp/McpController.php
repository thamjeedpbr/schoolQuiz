<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Controllers\Controller;
use App\Models\Mcp\McpConnection;
use App\Models\User;
use App\Services\Mcp\McpServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The MCP endpoint (Streamable HTTP transport, JSON responses, stateless).
 *
 * JSON-RPC, not the student API's envelope: MCP clients speak the protocol,
 * and this sits outside `api/v1` on purpose.
 */
final class McpController extends Controller
{
    public function __construct(private readonly McpServer $server) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $raw = $request->getContent();
        $payload = json_decode($raw, true);

        if ($raw === '' || ($payload === null && json_last_error() !== JSON_ERROR_NONE)) {
            return response()->json($this->server->error(null, -32700, 'Parse error'), 400);
        }

        /** @var User $user */
        $user = $request->user();
        /** @var McpConnection $connection */
        $connection = $request->attributes->get('mcp_connection');

        // Batches (protocol 2025-03-26).
        if (is_array($payload) && array_is_list($payload)) {
            $max = (int) config('mcp.max_batch');

            if ($payload === [] || count($payload) > $max) {
                return response()->json($this->server->error(null, -32600, "Send 1-{$max} messages per request."), 400);
            }

            $replies = array_values(array_filter(array_map(
                fn (mixed $m): ?array => $this->server->handle($m, $user, $connection),
                $payload,
            )));

            return $replies === [] ? response('', 202) : response()->json($replies);
        }

        $reply = $this->server->handle($payload, $user, $connection);

        return $reply === null ? response('', 202) : response()->json($reply);
    }

    /** No server-to-client stream: the spec allows answering GET with 405. */
    public function stream(): Response
    {
        return response('', 405, ['Allow' => 'POST']);
    }
}
