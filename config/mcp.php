<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| AI connectors (MCP server)
|--------------------------------------------------------------------------
|
| The admin panel is also reachable as a remote MCP server at /mcp, so an
| administrator can work on the question bank from Claude, ChatGPT or any other
| MCP client. Clients sign in with OAuth 2.1 (dynamic client registration +
| PKCE, consent on an admin-panel screen) or with a personal token made under
| System -> AI connectors.
|
| Every tool acts as ONE panel user and goes through the same policies,
| validation and Actions as the panel, so an assistant can never do more than
| that person could by clicking. Full design: docs/ai-connectors.md.
|
*/

return [
    // Off: /mcp answers 503 and no new connection can be approved.
    'enabled' => (bool) env('MCP_ENABLED', true),

    // Public base URL (issuer + resource). Empty = the request's scheme and
    // host, which is right behind a correctly configured proxy.
    'base_url' => env('MCP_BASE_URL', ''),

    'server_name' => 'School Quiz admin',

    // OAuth lifetimes.
    'access_token_ttl' => (int) env('MCP_ACCESS_TOKEN_TTL', 3600),            // seconds
    'refresh_token_ttl_days' => (int) env('MCP_REFRESH_TOKEN_TTL_DAYS', 90),   // sliding
    'auth_code_ttl' => 600,                                                    // seconds
    'authorize_request_ttl' => 1800,                                           // consent screen, seconds
    'refresh_reuse_grace_seconds' => 60,                                       // retry window before a replay revokes

    // Personal tokens (Claude Code, Claude Desktop, scripts): days until expiry.
    'personal_token_days' => [30, 90, 365],

    // How long a get_upload_link link works, in minutes.
    'upload_link_minutes' => 30,

    // Largest tool result returned to the assistant, in characters.
    'max_result_chars' => 60000,

    // Most JSON-RPC messages accepted in one batch request.
    'max_batch' => 20,

    // Most questions in one create_questions call.
    'max_questions_per_call' => 50,

    // Audit rows older than this are pruned by `mcp:prune`.
    'audit_retention_days' => 90,
];
