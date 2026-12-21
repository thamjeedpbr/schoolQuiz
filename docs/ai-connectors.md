# AI connectors (the admin panel as an MCP server)

An administrator can work on the question bank from **Claude** or **ChatGPT** by
chatting: "add 20 class-4 maths questions on fractions in Malayalam", "which class has
the fewest science questions?", "publish the ones I just checked". The panel exposes a
remote **MCP server** at `/mcp`; the assistant signs in as one panel user and works
through the same rules as the screens.

The design is adapted from QuikPair's AI connectors (`../Quikpair/Quikpair-Backend-connections`,
`app/Services/Mcp`): a hand-written, stateless Streamable-HTTP server plus its own
OAuth 2.1 authorization server. No package.

## Connecting

The server URL is shown on **System → AI connectors** (`/admin/ai-connectors`) -
`https://<host>/mcp`.

- **Claude** (claude.ai, desktop): Settings → Connectors → *Add custom connector*, paste
  the URL. Claude opens the panel's sign-in; the admin logs in and chooses **Allow**.
- **ChatGPT**: Settings → Apps & Connectors → Advanced → *Developer mode*, then *Create*,
  paste the URL, authentication OAuth.
- **Claude Code / scripts**: create a *personal token* on the same screen (shown once),
  then

  ```bash
  claude mcp add --transport http school-quiz https://<host>/mcp --header "Authorization: Bearer sq_mcp_…"
  ```

Claude and ChatGPT must reach the server from the internet, so a connector added to
claude.ai cannot reach `schoolquiz.test`. Test locally with Claude Code and a personal
token, or put the local site behind a tunnel and set `MCP_BASE_URL` to it.

## Who, and what

- **Who may connect:** exactly who may open the panel - `admin`, `super_admin`,
  `content_editor` (`McpAccess`, mirroring `EnsureAdmin`), with an active account.
  Checked again on **every** call, so removing someone's role cuts their assistant off
  at once.
- **What it may do:** whatever that user's role may do in the panel. Every tool checks
  the panel's own policy (`QuestionPolicy`): an editor's assistant writes and verifies,
  only an admin's publishes and archives.
- **Read only vs Read & write** is chosen on the consent screen (or the token form). A
  read-only connection is never offered a write tool and is refused one called anyway.
- **Nothing is deleted.** There is no permanent-delete tool; archive is the furthest it goes.

## Tools

| Tool | Writes | Does |
|---|---|---|
| `get_current_user` | | who the assistant acts as, and what the role allows |
| `list_lookups` | | ids of classes, subjects, topics, exam categories, levels, groups; enum values |
| `search_questions` | | filtered, paginated list of the bank |
| `get_question` | | one question in full, **answer key included** (admin view) |
| `question_bank_stats` | | counts by status, verification, class × subject |
| `create_questions` | ✓ | 1-50 questions, shared `defaults`, each validated and saved on its own |
| `update_question` | ✓ | changes only the fields sent |
| `verify_questions` | ✓ | the verified tick (only on the user's say-so) |
| `set_question_status` | ✓ | publish / unpublish / archive |
| `link_translation` | ✓ | pair (or unpair) the ml and en versions |
| `add_questions_to_group` | ✓ | append questions to a question group |
| `create_topic` | ✓ | a topic under a subject (returns the existing one on a name match) |

A tool is a thin adapter like a controller (`app/Services/Mcp/Tools`):

- **Validation is the panel's.** `create_questions` and `update_question` run
  `StoreQuestionRequest` / `UpdateQuestionRequest` over the arguments (`Tool::validateWith`),
  so sanitising, option rules and the group-medium check are identical to the form.
- **Saving is the panel's.** `SaveQuestion` writes the question and its options in one
  transaction; `created_by` is the connected user.
- **Everything new is an unverified draft.** Status is never accepted on create or
  update - it goes through `set_question_status`, where `publish` is checked and
  `approved_by` stamped exactly as the panel does. A student is only ever served a
  question that is published **and** verified, so nothing an assistant writes reaches a
  child until a person has checked it.
- **A partial edit stays partial.** The form request fills in `options`/`payload` as null
  when absent (the panel always posts them); `update_question` keeps only the keys that
  were sent, so changing the difficulty cannot wipe the answer key.
- Pictures (image questions, icons) are not uploaded through MCP - the assistant hands
  the user the question's `edit_url`.

Adding a capability: a new `Tool` subclass, one line in `McpTools::TOOLS`, a test in
`tests/Feature/McpTest.php`. Call the panel's request classes, policies and Actions;
never decide something the panel decides differently.

## Protocol and OAuth

`routes/mcp.php`, loaded at the site root (clients look for `/.well-known/*` there),
with no session and no CSRF.

- `POST /mcp` - JSON-RPC 2.0 (single or batch), stateless, JSON replies. `GET`/`DELETE`
  answer 405 (no server-to-client stream). Protocol versions 2024-11-05 → 2025-11-25.
  This is **not** the student API's envelope and is not under `api/v1`.
- Unauthenticated calls get 401 with `WWW-Authenticate: Bearer resource_metadata=…`
  (RFC 9728), which is what starts sign-in in Claude and ChatGPT.
- `/.well-known/oauth-protected-resource[/mcp]`, `/.well-known/oauth-authorization-server[/mcp]`.
- `POST /oauth/register` - open dynamic client registration (RFC 7591). A client row
  grants nothing; the consent does. A name claiming "Claude"/"ChatGPT" with a redirect
  outside their domains is shown as *Unverified app (host)*.
- `GET /oauth/authorize` - PKCE **S256 required**. Bad client or redirect URI → an error
  page, never a redirect (no open redirect). Otherwise the request is sealed into an
  encrypted, expiring ticket and the browser goes to `/admin/connect/authorize` - the
  panel's consent screen, behind the panel's login.
- `POST /oauth/token` - `authorization_code` (single use, 10 min) and `refresh_token`.
  Access tokens live an hour, refresh tokens 90 days, sliding; **refresh rotates both**,
  and replaying a rotated-away refresh token after a 60-second grace revokes the
  connection (a leaked token).
- `POST /oauth/revoke` (RFC 7009).

Tokens are stored only as SHA-256 hashes (`sq_mcp_` access, `sq_mcr_` refresh,
`sq_mca_` code prefixes).

## Tables

| Table | Holds |
|---|---|
| `mcp_clients` | assistant apps registered through OAuth |
| `mcp_auth_codes` | one-time codes between consent and token exchange |
| `mcp_connections` | one row per connected assistant (OAuth grant or personal token); revoke = `revoked_at` |
| `mcp_tool_calls` | audit: every tool call, what it touched, error, duration |

`php artisan mcp:prune` (scheduled 03:40) drops audit rows older than 90 days, spent
codes and clients that never got a connection.

## Configuration

`config/mcp.php`: `MCP_ENABLED` (off → `/mcp` answers 503 and nothing can be approved),
`MCP_BASE_URL` (public origin, if the request host is wrong behind a proxy),
`MCP_ACCESS_TOKEN_TTL`, `MCP_REFRESH_TOKEN_TTL_DAYS`, token lifetimes for personal
tokens, result size and batch limits.

## Not built

- Image upload, question groups' create/edit, banners, plans, subscriptions, students
  and the help desk are panel-only for now. Each is a new tool when wanted.
- No listing in the ChatGPT/Claude app directories - it is a custom connector.
