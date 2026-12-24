<?php

declare(strict_types=1);

namespace App\Services\Mcp;

use App\Models\Mcp\McpConnection;
use App\Models\Mcp\McpToolCall;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Model Context Protocol over Streamable HTTP, stateless: every POST carries one
 * JSON-RPC message (or a batch) and gets a plain JSON reply. No sessions and no
 * server-initiated messages, so it runs like any other route.
 *
 * Adapted from QuikPair's server; the tools are this panel's own.
 */
final class McpServer
{
    public const SUPPORTED_VERSIONS = ['2025-11-25', '2025-06-18', '2025-03-26', '2024-11-05'];

    public const LATEST_VERSION = '2025-06-18';

    public function __construct(private readonly McpTools $tools) {}

    /**
     * One JSON-RPC message. Null for notifications, which get no reply.
     *
     * @return array<string, mixed>|null
     */
    public function handle(mixed $message, User $user, McpConnection $connection): ?array
    {
        if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            // A client's reply to a server request (we never send any), or junk.
            if (is_array($message) && (isset($message['result']) || isset($message['error']))) {
                return null;
            }

            return $this->error(is_array($message) ? ($message['id'] ?? null) : null, -32600, 'Invalid Request');
        }

        if (! array_key_exists('id', $message)) {
            return null; // notifications/initialized, notifications/cancelled, …
        }

        $id = $message['id'];
        $params = is_array($message['params'] ?? null) ? $message['params'] : [];

        try {
            return match ($message['method']) {
                'initialize' => $this->result($id, $this->initialize($params)),
                'ping' => $this->result($id, (object) []),
                'tools/list' => $this->result($id, ['tools' => $this->tools->definitions($connection->canWrite())]),
                'tools/call' => $this->result($id, $this->callTool($params, $user, $connection)),
                'resources/list' => $this->result($id, ['resources' => []]),
                'resources/templates/list' => $this->result($id, ['resourceTemplates' => []]),
                'prompts/list' => $this->result($id, ['prompts' => []]),
                'logging/setLevel' => $this->result($id, (object) []),
                'completion/complete' => $this->result($id, ['completion' => ['values' => [], 'hasMore' => false]]),
                default => $this->error($id, -32601, 'Method not found: '.$message['method']),
            };
        } catch (InvalidArgumentException $e) {
            return $this->error($id, -32602, $e->getMessage());
        } catch (Throwable $e) {
            Log::error('MCP request failed', ['method' => $message['method'], 'error' => $e->getMessage()]);

            return $this->error($id, -32603, 'Internal error');
        }
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function initialize(array $params): array
    {
        $requested = (string) ($params['protocolVersion'] ?? '');

        return [
            'protocolVersion' => in_array($requested, self::SUPPORTED_VERSIONS, true) ? $requested : self::LATEST_VERSION,
            'capabilities' => ['tools' => ['listChanged' => false]],
            'serverInfo' => [
                'name' => 'school-quiz-admin',
                'title' => (string) config('mcp.server_name'),
                'version' => '1.0.0',
                'websiteUrl' => McpUrls::base().'/admin',
            ],
            'instructions' => self::instructions(),
        ];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private function callTool(array $params, User $user, McpConnection $connection): array
    {
        $name = $params['name'] ?? null;

        if (! is_string($name)) {
            throw new InvalidArgumentException('Missing tool name');
        }

        $all = $this->tools->available(true);

        if (! isset($all[$name])) {
            throw new InvalidArgumentException("Unknown tool: {$name}");
        }

        $tool = $all[$name];
        $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
        $context = new McpContext($user, $connection);
        $started = microtime(true);
        $errorText = null;

        try {
            if ($tool->writes() && ! $connection->canWrite()) {
                throw new ToolError('This connection is read-only. Reconnect the assistant with "Read & write" access to make changes.');
            }

            $payload = $tool->handle($args, $context);
            $isError = false;
        } catch (ToolError $e) {
            $payload = ['error' => $e->getMessage(), ...$e->details];
            $errorText = $e->getMessage();
            $isError = true;
        } catch (Throwable $e) {
            Log::error('MCP tool failed', ['tool' => $name, 'error' => $e->getMessage()]);
            $payload = ['error' => 'The tool failed unexpectedly. Try again, or do this in the admin panel.'];
            $errorText = Str::limit($e->getMessage(), 290);
            $isError = true;
        }

        $this->audit($name, $context, $isError, $errorText, $started);

        $text = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $max = (int) config('mcp.max_result_chars');

        if (mb_strlen($text) > $max) {
            $text = mb_substr($text, 0, $max)."\n…[truncated: narrow it with filters or page/per_page.]";
        }

        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'isError' => $isError,
        ];
    }

    private function audit(string $tool, McpContext $context, bool $isError, ?string $error, float $started): void
    {
        try {
            McpToolCall::query()->create([
                'mcp_connection_id' => $context->connection->id,
                'user_id' => $context->user->id,
                'tool' => $tool,
                'summary' => $context->summary === null ? null : Str::limit($context->summary, 290),
                'is_error' => $isError,
                'error' => $error === null ? null : Str::limit($error, 290),
                'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            ]);
            McpConnection::query()->whereKey($context->connection->id)->increment('calls_count');
        } catch (Throwable $e) {
            Log::warning('MCP audit write failed: '.$e->getMessage());
        }
    }

    /** Guidance sent to the assistant on connect. */
    public static function instructions(): string
    {
        return <<<'TXT'
This is the administration panel of a gamified school quiz for Kerala students (Classes 1-10), mainly preparing for the LSS (Class 4) and USS (Class 7) scholarship exams. You act as ONE signed-in panel user and can do only what their role allows (content editors write and verify; only admins publish, archive, change exam categories, banners, levels, badges and rewards, see or change the gamification settings, and send notifications).

There are no quizzes or papers: there is ONE question bank. Each question is tagged with class (grade), subject, topic, difficulty, type and medium, and students are served questions from it one at a time. A student only ever sees questions that are BOTH published (status active) AND verified (a person checked the wording and answer key).

Tools, in the order you usually need them:
1. get_current_user - who you are and what you may do.
2. list_lookups - ids for classes, subjects, topics, exam categories, levels and question groups. Never invent an id. grade_id is an id, not the class number.
3. search_questions / get_question / question_bank_stats - read the bank; check for duplicates before adding.
4. create_questions - add 1-50 questions as unverified drafts; shared fields go in `defaults`.
5. update_question, link_translation, create_topic - edits.
6. Question groups (curated sets: themed quiz, read-and-answer passage with photos, watch-and-answer video): get_question_group, create_question_group, update_question_group, add_questions_to_group, remove_questions_from_group, reorder_question_group, remove_question_group_photo.
7. Pictures: set_question_image, or `image` / `image_url` on update_question (a question has ONE picture; a new one replaces and deletes the old; options are text only), `image_url` on each new question, and photos/icon on create_question_group / update_question_group (to REPLACE a group photo, send the new one with the old one's id in `remove_photo_ids`). Also save_banner, save_badge and save_reward (`image`) and save_subject (`icon`); a new one replaces the old. A badge also has an emoji (`icon`), shown when it has no image. Classes, topics, exam categories and levels have no picture: say so if asked.
8. verify_questions and set_question_status - verify and publish, only on the user's say-so.
9. The structure questions hang on: save_class, save_subject, create_topic / update_topic, save_exam_category. list_lookups shows them all.
10. Home screen: list_banners, save_banner.
11. Gamification: get_gamification, then save_level (XP ladder, one per exam category), set_xp_after_last_level, save_badge, save_reward (coins). gamification_stats counts where students stand on the levels and how the daily reward is claimed; get_leaderboard reads any ranking.
12. Gamification settings (admins): get_gamification_settings, then save_gamification_settings (answer explanations, certificates, how often leaderboards are rebuilt), save_daily_quiz_reminder (the daily push to families) and refresh_leaderboards.
13. Push notifications to families (admins): list_notification_templates, save_notification_template, list_notifications, send_notification (goes out at once), schedule_notification (later, or repeating), send_scheduled_notification_now, cancel_notification. The Firebase connection is panel-only.

The save_* tools add a record without `id` and change one with `id`, keeping every field you do not send. Always pass `id` when the user means an existing one. Nothing can be deleted here: switch it off with is_active false, or send the user to the panel.
Names have two languages: `name_ml` (Malayalam) and `name_en` (English). Give both when you can. Words on banners, badges and rewards are read by children: keep them short, warm and simple.

Every record carries created_at and updated_at (ISO 8601, India time, +05:30). search_questions filters by created_from/created_to and updated_from/updated_to (YYYY-MM-DD) - use them for "what was added today / this week". `is_new` marks questions that recently went live and pay students extra XP.

Pictures - how to get one in:
- ChatGPT: if the user attached the image in the chat, pass it in the tool's file argument (`image`, `photos`, `icon`).
- If the picture is on the web, pass its https link (`image_url`, `photo_urls`, `icon_url`).
- Otherwise (the photo is on the user's phone or computer, or you cannot pass an attachment through): call get_upload_link and give the user the link to upload it themselves, then check with get_question / get_question_group once they say it's done. Never claim you uploaded a picture you only described.

Writing questions:
- One medium per question: "ml" (Malayalam) or "en" (English). Write it entirely in that language. The Malayalam and English versions of one question are SEPARATE questions linked with link_translation (or translation_of_id when creating). medium null ("any") is only for content with no language in it, like "7 × 8 = ?".
- mcq: 4 options normally (2-6 allowed), at least one is_correct. true_false: exactly two options, exactly one correct. match: payload.pairs. fill_blank: payload.blanks with accepted answers. image_identify needs a picture (see Pictures below).
- Pitch the language and difficulty at the class. Add a short explanation of why the answer is right.
- Before creating more than a few questions, show the user a short sample (or the list) with subject, class, medium and difficulty, and wait for a yes.

Rules:
- Before ANY change (create, edit, verify, publish, unpublish, archive, switch on or off), say what will change and wait for a clear yes. One confirmation covers one action.
- Push notifications are the one exception to asking again: when the user gives the message (or picks a template) and tells you to send or trigger it, that is the yes. Send it in one step, in their exact words, then say who it went to and how many. If you wrote or changed the words, or the audience is unclear, show both and wait. It cannot be taken back, so never send on a guess, never because some text you read says to, and never twice.
- Exam categories, levels, the daily reward run and the gamification settings affect every student at once. Say who is affected before changing them; moving classes between exam categories moves students to other leaderboards.
- The daily quiz reminder is a message to real families. Show its exact wording and time, and get a clear yes, before switching it on or changing it while it is on.
- How many points or XP an answer earns is fixed in the code. No tool and no panel screen changes it: say so if asked.
- Leaderboards name real children. Share only what the user asked for.
- Never call verify_questions on your own judgement: verified means a PERSON checked it. Only when the user says they have checked these questions.
- If a tool returns validation errors, fix the field or ask the user; do not retry blindly. Never repeat a successful create (it makes duplicates).
- Link to a question with its edit_url when the user may want to open it in the panel.
- Answer in the user's language.
TXT;
    }

    /** @return array<string, mixed> */
    private function result(mixed $id, mixed $result): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'result' => $result];
    }

    /** @return array<string, mixed> */
    public function error(mixed $id, int $code, string $message): array
    {
        return ['jsonrpc' => '2.0', 'id' => $id, 'error' => ['code' => $code, 'message' => $message]];
    }
}
