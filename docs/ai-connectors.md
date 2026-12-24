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
- **Nothing is deleted.** There is no permanent-delete tool: a question is archived at
  most, and a subject, banner, badge or reward is switched off (`is_active` false). A
  level has no switch, so removing one is done in the panel.

## Tools

| Tool | Writes | Does |
|---|---|---|
| `get_current_user` | | who the assistant acts as, and what the role allows |
| `list_lookups` | | ids of classes, subjects, topics, exam categories, levels, groups; enum values |
| `search_questions` | | filtered, paginated list of the bank |
| `get_question` | | one question in full, **answer key included** (admin view) |
| `question_bank_stats` | | counts by status, verification, exam category, class × subject; one category with `exam_category_id` |
| `create_questions` | ✓ | 1-50 questions, shared `defaults`, each validated and saved on its own |
| `update_question` | ✓ | changes only the fields sent, the picture included (`image`, `image_url`, `remove_image`) |
| `verify_questions` | ✓ | the verified tick (only on the user's say-so) |
| `set_question_status` | ✓ | publish / unpublish / archive |
| `link_translation` | ✓ | pair (or unpair) the ml and en versions |
| `set_question_image` | ✓ | a question's picture (set, replace or remove) |
| `get_question_group` | | one group in full: passage/video, photos with ids, questions in order |
| `create_question_group` | ✓ | a group (starts inactive), with photos/icon, existing questions (`question_ids`) and new ones written straight into it (`questions`) - one call |
| `update_question_group` | ✓ | changes only the fields sent; the icon is replaced, photos are added - or replaced, with the old ones in `remove_photo_ids`; `remove_icon` |
| `add_questions_to_group` | ✓ | append existing questions (`ids`) and/or new ones (`new_questions`) to a question group |
| `remove_questions_from_group` | ✓ | take questions out of a group (the questions stay) |
| `reorder_question_group` | ✓ | the order of a group's questions; takes the complete list |
| `remove_question_group_photo` | ✓ | delete one photo, or the icon |
| `get_upload_link` | ✓ | a signed 30-minute link where the user uploads pictures themselves |
| `create_topic` | ✓ | a topic under a subject (returns the existing one on a name match) |
| `update_topic` | ✓ | a topic's names, subject, class, parent, order, active |
| `save_subject` | ✓ | add or change a subject of one exam category, with its icon |
| `save_class` | ✓ | add or change a school class |
| `save_exam_category` | ✓ admin | add or change an exam category and the classes ticked against it |
| `list_banners` | | home-screen banners, off and expired ones included |
| `save_banner` | ✓ admin | add or change a banner, with its picture and dates |
| `get_gamification` | | the level ladders, badges (with how many earned each) and rewards |
| `save_level` | ✓ admin | add or change a level and the XP it needs |
| `set_xp_after_last_level` | ✓ admin | the XP every level past the last one costs (System → Settings) |
| `save_badge` | ✓ admin | add or change a badge, its requirement, emoji and image |
| `save_reward` | ✓ admin | add or change a reward, its coins and image |
| `gamification_stats` | | the Levels and Rewards screens' summaries: students per level, claims, coins paid (counts only) |
| `get_leaderboard` | | one board as Reports → Leaderboards shows it, any scope, period, area and subject |
| `get_gamification_settings` | admin | explanations, certificates, leaderboard intervals and last rebuilds, the daily quiz reminder |
| `save_gamification_settings` | ✓ admin | change those switches and intervals (System → Settings) |
| `save_daily_quiz_reminder` | ✓ admin | the daily quiz reminder: on/off, time, wording (System → Push notifications) |
| `refresh_leaderboards` | ✓ admin | "Refresh now" for one group of boards |
| `list_notification_templates` | admin | the saved push messages, by moment |
| `save_notification_template` | ✓ admin | add or change one, or switch it off |
| `list_notifications` | admin | the waiting ones, or what was sent and how many it reached |
| `send_notification` | ✓ admin | send one **now**, in new words or from a template |
| `schedule_notification` | ✓ admin | send one later, once or repeating |
| `send_scheduled_notification_now` | ✓ admin | "Send now" on a waiting one |
| `cancel_notification` | ✓ admin | stop a waiting one, and its series |

Every record an assistant reads carries `created_at` and `updated_at` (questions also
`created_by`, `verified_at`, `published_at`/`published_by`), as ISO 8601 in India time,
e.g. `2026-12-21T14:05:00+05:30`. `search_questions` filters on `created_from`/`created_to`
and `updated_from`/`updated_to` (whole India days, `YYYY-MM-DD`) and sorts `newest`,
`oldest` or `recently_updated`.

Questions carry `is_new` (and in full `first_live_at`, `new_until`): served now, and first live
within `quiz.feed.new_question_days`. `search_questions` filters on it. Whether it pays the
extra XP also depends on the child having joined before it went live (`Question::isNewTo`).
Filtering or counting by exam category treats an untagged question as the default category's,
as serving does.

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
- **Groups go through `SaveQuestionGroup`**, the action the panel's group form now uses
  too: the same rules (passage required for read-and-answer, photos only there, at most
  10, icon PNG/WebP), the same save.

## The panel's simple forms (`save_*`)

Classes, subjects, topics, exam categories, banners, levels, badges and rewards are all
the same screen in the panel (`CrudController`), and here they are all the same tool
(`Tools\SavePanelRecord`): without `id` it adds, with `id` it changes only what is sent.

- **One save.** `PanelForm` fills in the panel's form and calls the screen's own
  `CrudController::save()` - the method the panel's `store`/`update` use - so the rules,
  the column mapping, the picture and, for an exam category, moving students
  (`ResyncExamCategories`) are identical. A partial edit starts from
  `PanelForm::values()`, what the edit form would have shown.
- **The category is named, never read from a session.** `exam_category_id` on a new
  subject, banner or level (default: the default category); `AdminCategory::using()` puts
  it in place for that one save. An existing record stays in its category.
- **Who:** `AdminPolicy`. Classes, subjects and topics - editors too (`manageTaxonomy`);
  exam categories, banners, levels, badges and rewards - administrators only
  (`manageSystem`), because they reach every student at once.
- **New exam categories, banners, badges and rewards start switched off** unless the call
  says `is_active: true`. A new exam category also goes last in `order` and unpublished,
  so it can never become the default one by accident.
- An unknown field is refused rather than ignored, so an assistant cannot report a change
  that did not happen.

## Gamification beyond the forms

Each shares the panel's code, so the two cannot disagree:

- **Settings:** `save_gamification_settings` takes from `SettingsController::rules()` the rules
  of the fields it was sent and saves with `SettingsController::store()`. The other settings on
  that screen (sign-up, WhatsApp, storage, screenshots) are refused as unknown fields.
- **Reminder:** `save_daily_quiz_reminder` lays the fields sent over
  `PushNotificationController::reminderForm()` and saves with `storeReminder()`. It messages
  real families, so the assistant is told to show the wording and wait for a yes.
- **Leaderboards:** the report and `get_leaderboard` both open a board through
  `LeaderboardReport::open()`. The tool returns the report's own columns - name, class, school,
  points, answered, accuracy - and no id or contact detail. An unknown scope or period is
  refused, where the screen falls back to its default board.
- **Summaries:** `JourneyOverview::summary()` is for one exam category's ladder and students;
  the Levels screen passes its working category, the tool the one it is told.
- **Not editable anywhere:** what an answer earns (`quiz.scoring`, `quiz.xp`) is config, changed
  by a deploy.

## Push notifications

The tools share `Tools\NotificationTool` and call the Actions behind the panel's buttons, so
the rules, the limit a minute and the guards against sending twice are the panel's own
([`push-notifications.md`](push-notifications.md)).

- **One step.** "Say this, and trigger it" is the yes: the assistant sends without asking
  again. If it wrote the words itself, or the audience is unclear, it shows them first. This
  is the one exception to "confirm before every change", and it is in the tool descriptions
  and `McpServer::instructions()`.
- **The audience is always named.** `audience` is required, and an unknown field is refused, so
  a misspelt filter cannot turn one class into every family.
- **It answers with who and how many**: the audience, families and devices, and says so when
  Firebase is not connected. `list_notifications` has the delivery counts once the queue is done.
- **A repeated call does not send again.** The same `send_notification` or
  `schedule_notification` within 5 minutes returns the first one with `already_done`.
- **Firebase is out of reach.** The tools say only whether it is connected.

## Pictures

A photo cannot simply be "attached to the chat" and arrive: neither assistant reliably
hands a chat attachment to a connector added by URL. What each route does:

| Route | Works in | How |
|---|---|---|
| ChatGPT attachment | ChatGPT (Apps SDK file params; not guaranteed in developer mode) | tools declare `_meta["openai/fileParams"]` (`image`, `photos`, `icon`); ChatGPT sends `{download_url, file_id, …}` and the server downloads it |
| Web link | every client | `image_url`, `photo_urls`, `icon_url` - an https link the server downloads |
| Upload link | every client | `get_upload_link` returns a signed URL (30 min, one question, group, banner, subject, badge or reward, one user); the person opens it and picks the file. Claude Code can `curl -F "files[]=@photo.jpg" "<link>"` (JSON back) |

Claude passes attachments only to connectors listed in Anthropic's Connectors Directory
(the experimental `io.modelcontextprotocol/files` extension); a connector added by URL gets
none, so in Claude use a web link or the upload link. Base64 in tool arguments is not
offered - the model would have to type out every byte.

- **Downloads are request-forgery safe** (`RemoteImage`): https only, every resolved
  address must be public (no localhost, LAN, link-local or cloud metadata), re-checked on
  each redirect (at most 3) and pinned for the connection, 15-second timeout, 4 MB cap
  enforced while streaming.
- **A question has one picture.** A new one, from either tool or the upload link, replaces the
  old and deletes its file. Options are text only. A picture sent where it cannot go (on a
  option, on a level) is refused, never silently dropped.
- **A new question brings its picture** as `image_url` in create_questions and in a group's new
  questions; it is downloaded and checked before that question is saved.
- **Replacing a group photo** is one update_question_group call: the new photo and the old one's
  id. The old one goes only once the new one is in, and does not count towards the ten.
- **A badge has an emoji and an optional image** (`icon`, and `image` / `image_url` on save_badge);
  the image is shown instead of the emoji. A reward has the image only. Classes, topics, exam
  categories and levels have no picture.
- **Every picture passes the panel's rules** (`ImageAttacher`): the question form's
  `image` rule, `SaveQuestionGroup`'s `icon`/`photos` rules.
- **The upload page** (`/mcp/upload/{target}/{id}`, `UploadController`) trusts only its
  signature, names one target and one user, and re-checks that user's panel access on
  every request; editing the id or waiting past expiry gets 403.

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

`config/mcp.php`: `upload_link_minutes` (30), `MCP_ENABLED` (off → `/mcp` answers 503 and nothing can be approved),
`MCP_BASE_URL` (public origin, if the request host is wrong behind a proxy),
`MCP_ACCESS_TOKEN_TTL`, `MCP_REFRESH_TOKEN_TTL_DAYS`, token lifetimes for personal
tokens, result size and batch limits.

## Not built

- Plans, subscriptions, students, schools, the other settings, the Firebase connection and the help desk are
  panel-only for now.
  Each is a new tool when wanted.
- No listing in the ChatGPT/Claude app directories - it is a custom connector.

## A group with its own questions, in one call

`create_question_group` (`questions`) and `add_questions_to_group` (`new_questions`)
write new questions straight into a group - the panel's "New question for this group".
Each takes the group's medium, class, subject and exam category unless it says
otherwise, and is **group-only** (`is_general` false) unless it sets `is_general: true`,
which also serves it in the general feed. They arrive as unverified drafts. Every
question is validated with the panel's `StoreQuestionRequest` **before anything is
saved**; if one fails, neither the group nor any question is written, and the error
lists each failure by index (`Tools\GroupQuestions`).

