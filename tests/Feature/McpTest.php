<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Grade;
use App\Models\Mcp\McpConnection;
use App\Models\Mcp\McpToolCall;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Mcp\McpTokens;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

/*
| AI connectors: the admin panel as a remote MCP server (docs/ai-connectors.md).
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create(['name' => 'Asha Admin']);
    $this->editor = tap(User::factory()->create(['name' => 'Eby Editor']), fn (User $u) => $u->syncRoles(['content_editor']));
    $this->maths = Subject::query()->where('code', 'MATHS')->value('id');
    $this->class4 = Grade::query()->where('number', 4)->value('id');
});

/** A personal token for $user, as System -> AI connectors makes one. */
function mcpToken(User $user, string $access = 'write'): string
{
    [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

    McpConnection::query()->create([
        'user_id' => $user->id,
        'name' => 'Test assistant',
        'type' => McpConnection::TYPE_TOKEN,
        'access' => $access,
        'token_prefix' => McpTokens::displayPrefix($token),
        'access_token_hash' => $hash,
        'access_expires_at' => now()->addDays(30),
    ]);

    return $token;
}

/** @param  array<string, mixed>  $params */
function mcpRpc(string $token, string $method, array $params = []): TestResponse
{
    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], [
        'Authorization' => "Bearer {$token}",
    ]);
}

/**
 * Calls a tool and returns its decoded result plus whether it was an error.
 *
 * @param  array<string, mixed>  $args
 * @return array{0: array<string, mixed>, 1: bool}
 */
function mcpTool(string $token, string $tool, array $args = []): array
{
    $result = mcpRpc($token, 'tools/call', ['name' => $tool, 'arguments' => $args])->assertOk()->json('result');

    return [json_decode($result['content'][0]['text'], true), (bool) $result['isError']];
}

/** @return array<string, mixed> */
function mcpMcq(array $overrides = []): array
{
    return [
        'body' => '7 × 8 = ?',
        'options' => [
            ['body' => '54', 'is_correct' => false],
            ['body' => '56', 'is_correct' => true],
            ['body' => '58', 'is_correct' => false],
            ['body' => '64', 'is_correct' => false],
        ],
        ...$overrides,
    ];
}

it('asks an unauthenticated client to sign in, pointing at the OAuth metadata', function () {
    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize'])
        ->assertUnauthorized()
        ->assertHeader('WWW-Authenticate')
        ->assertJsonPath('error.code', -32001);

    expect($this->postJson('/mcp', [])->headers->get('WWW-Authenticate'))
        ->toContain('/.well-known/oauth-protected-resource/mcp');

    $this->getJson('/.well-known/oauth-protected-resource/mcp')
        ->assertOk()
        ->assertJsonPath('resource', url('/mcp'));

    $this->getJson('/.well-known/oauth-authorization-server')
        ->assertOk()
        ->assertJsonPath('code_challenge_methods_supported', ['S256'])
        ->assertJsonPath('registration_endpoint', url('/oauth/register'));
});

it('connects an assistant through OAuth: register, admin consent, PKCE exchange, refresh and revoke', function () {
    $client = $this->postJson('/oauth/register', [
        'client_name' => 'Claude',
        'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback'],
    ])->assertCreated()->json();

    $verifier = str_repeat('v', 64);
    $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

    $authorize = $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code',
        'client_id' => $client['client_id'],
        'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
        'state' => 'xyz',
    ]))->assertRedirect();

    $consentUrl = $authorize->headers->get('Location');
    expect($consentUrl)->toContain('/admin/connect/authorize');

    // Not signed in to the panel: the login screen comes first.
    $this->get($consentUrl)->assertRedirect(route('admin.login'));

    parse_str((string) parse_url($consentUrl, PHP_URL_QUERY), $query);

    $this->actingAs($this->admin)->get($consentUrl)->assertOk()->assertSee('Claude')->assertSee('Allow');

    $back = $this->actingAs($this->admin)
        ->post(route('admin.mcp.approve'), ['request' => $query['request'], 'access' => 'write'])
        ->assertRedirect();

    $location = (string) $back->headers->get('Location');
    expect($location)->toStartWith('https://claude.ai/api/mcp/auth_callback?');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $returned);
    expect($returned['state'])->toBe('xyz');

    // A wrong verifier is refused; the right one gets tokens, once.
    $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
        'code' => $returned['code'], 'code_verifier' => str_repeat('w', 64),
    ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

    $tokens = $this->post('/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $client['client_id'],
        'code' => $returned['code'], 'code_verifier' => $verifier,
    ])->assertOk()->json();

    expect($tokens['scope'])->toBe('admin:read admin:write');

    mcpRpc($tokens['access_token'], 'initialize', ['protocolVersion' => '2025-06-18'])
        ->assertOk()
        ->assertJsonPath('result.protocolVersion', '2025-06-18')
        ->assertJsonPath('result.serverInfo.name', 'school-quiz-admin');

    [$me] = mcpTool($tokens['access_token'], 'get_current_user');
    expect($me['name'])->toBe('Asha Admin')->and($me['connection']['can_make_changes'])->toBeTrue();

    // Refresh rotates both tokens; the old access token stops working.
    $refreshed = $this->post('/oauth/token', [
        'grant_type' => 'refresh_token', 'client_id' => $client['client_id'], 'refresh_token' => $tokens['refresh_token'],
    ])->assertOk()->json();

    mcpRpc($tokens['access_token'], 'ping')->assertUnauthorized();
    mcpRpc($refreshed['access_token'], 'ping')->assertOk();

    // Replaying the rotated-away refresh token after the grace window revokes the connection.
    $this->travel(5)->minutes();
    $this->post('/oauth/token', [
        'grant_type' => 'refresh_token', 'client_id' => $client['client_id'], 'refresh_token' => $tokens['refresh_token'],
    ])->assertStatus(400);

    mcpRpc($refreshed['access_token'], 'ping')->assertUnauthorized();
    expect(McpConnection::query()->sole()->revoked_at)->not->toBeNull();
});

it('sends a denial back to the assistant, and refuses unregistered redirects without redirecting', function () {
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['https://chatgpt.com/connector_platform_oauth_redirect']])
        ->assertCreated()
        ->assertJsonPath('client_name', 'ChatGPT')
        ->json();

    $params = [
        'response_type' => 'code', 'client_id' => $client['client_id'],
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256', 'state' => 's1',
    ];

    $this->get('/oauth/authorize?'.http_build_query([...$params, 'redirect_uri' => 'https://evil.example/cb']))
        ->assertStatus(400);

    $consent = $this->get('/oauth/authorize?'.http_build_query([...$params, 'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect']))
        ->headers->get('Location');
    parse_str((string) parse_url((string) $consent, PHP_URL_QUERY), $query);

    $location = $this->actingAs($this->admin)
        ->post(route('admin.mcp.deny'), ['request' => $query['request']])
        ->headers->get('Location');

    expect($location)->toContain('error=access_denied')->toContain('state=s1');
    expect(McpConnection::query()->count())->toBe(0);
});

it('does not let a non-panel account approve a connection', function () {
    $parent = User::factory()->create();
    $client = $this->postJson('/oauth/register', ['redirect_uris' => ['https://claude.ai/cb']])->json();

    $consent = $this->get('/oauth/authorize?'.http_build_query([
        'response_type' => 'code', 'client_id' => $client['client_id'], 'redirect_uri' => 'https://claude.ai/cb',
        'code_challenge' => str_repeat('a', 43), 'code_challenge_method' => 'S256',
    ]))->headers->get('Location');
    parse_str((string) parse_url((string) $consent, PHP_URL_QUERY), $query);

    $this->actingAs($parent)->post(route('admin.mcp.approve'), ['request' => $query['request'], 'access' => 'write'])
        ->assertForbidden();
});

it('adds questions as unverified drafts that students are never served', function () {
    $token = mcpToken($this->admin);

    [$result, $isError] = mcpTool($token, 'create_questions', [
        'defaults' => ['subject_id' => $this->maths, 'grade_id' => $this->class4, 'medium' => 'en', 'type' => 'mcq', 'difficulty' => 'easy'],
        'questions' => [
            mcpMcq(),
            mcpMcq(['body' => 'No correct answer', 'options' => [['body' => 'a', 'is_correct' => false], ['body' => 'b', 'is_correct' => false]]]),
            mcpMcq(['body' => '9 × 9 = ?', 'status' => 'active']),
        ],
    ]);

    expect($isError)->toBeFalse()
        ->and($result['created'])->toHaveCount(2)
        ->and($result['failed'])->toHaveCount(1)
        ->and($result['failed'][0]['index'])->toBe(1)
        ->and($result['failed'][0]['errors'])->toHaveKey('options');

    $questions = Question::query()->with('options')->get();

    expect($questions)->toHaveCount(2)
        ->and($questions->every(fn (Question $q) => $q->status === ContentStatus::Draft))->toBeTrue()
        ->and($questions->every(fn (Question $q) => ! $q->isVerified()))->toBeTrue()
        ->and($questions->every(fn (Question $q) => $q->created_by === $this->admin->id))->toBeTrue()
        ->and($questions->first()->options->where('is_correct', true)->pluck('body')->all())->toBe(['56'])
        ->and(Question::query()->servable()->count())->toBe(0);

    expect(McpToolCall::query()->sole())
        ->tool->toBe('create_questions')
        ->is_error->toBeFalse();
});

it('reads the bank back with the answer key, and edits without wiping options', function () {
    $token = mcpToken($this->admin);
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, 2)->create(['body' => 'Find the odd one out']);

    [$found] = mcpTool($token, 'search_questions', ['query' => 'odd one']);
    expect($found['total'])->toBe(1)->and($found['questions'][0]['id'])->toBe($question->id);

    [$full] = mcpTool($token, 'get_question', ['id' => $question->id]);
    expect($full['options'])->toHaveCount(4)
        ->and(collect($full['options'])->where('is_correct', true))->toHaveCount(1)
        ->and($full['edit_url'])->toBe(route('admin.questions.edit', $question));

    [$updated, $isError] = mcpTool($token, 'update_question', ['id' => $question->id, 'difficulty' => 'hard']);

    expect($isError)->toBeFalse()->and($updated['difficulty'])->toBe('hard');
    expect($question->fresh()->options)->toHaveCount(4);
});

it('lets an editor verify but not publish, and an admin publish', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();
    $editor = mcpToken($this->editor);

    [$verified] = mcpTool($editor, 'verify_questions', ['ids' => [$question->id], 'verified' => true]);
    expect($verified['updated'])->toBe([$question->id])
        ->and($question->fresh()->verified_by)->toBe($this->editor->id);

    [$refused] = mcpTool($editor, 'set_question_status', ['ids' => [$question->id], 'status' => 'active']);
    expect($refused['updated'])->toBe([])->and($refused['refused'])->toBe([$question->id])
        ->and($question->fresh()->status)->toBe(ContentStatus::Draft);

    [$published] = mcpTool(mcpToken($this->admin), 'set_question_status', ['ids' => [$question->id], 'status' => 'active']);
    expect($published['updated'])->toBe([$question->id]);

    $question->refresh();
    expect($question->status)->toBe(ContentStatus::Active)
        ->and($question->approved_by)->toBe($this->admin->id);
});

it('hides and refuses write tools on a read-only connection', function () {
    $token = mcpToken($this->admin, 'read');

    $names = collect(mcpRpc($token, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');

    expect($names)->toContain('search_questions', 'get_question', 'list_lookups')
        ->not->toContain('create_questions', 'set_question_status', 'verify_questions');

    [$result, $isError] = mcpTool($token, 'create_questions', [
        'questions' => [mcpMcq(['subject_id' => $this->maths, 'type' => 'mcq', 'difficulty' => 'easy', 'medium' => 'en'])],
    ]);

    expect($isError)->toBeTrue()->and($result['error'])->toContain('read-only')
        ->and(Question::query()->count())->toBe(0);
});

it('cuts off an assistant the moment its user leaves the panel or it is revoked', function () {
    $token = mcpToken($this->editor);
    mcpRpc($token, 'ping')->assertOk();

    $this->editor->syncRoles([]);
    mcpRpc($token, 'ping')->assertForbidden();

    $this->editor->syncRoles(['content_editor']);
    $connection = McpConnection::query()->sole();

    $this->actingAs($this->editor)
        ->delete(route('admin.mcp.destroy', $connection))
        ->assertRedirect(route('admin.mcp.index'));

    mcpRpc($token, 'ping')->assertUnauthorized();
});

it('makes a personal token on the AI connectors screen and shows it once', function () {
    $this->actingAs($this->admin)->get(route('admin.mcp.index'))->assertOk()->assertSee(url('/mcp'));

    $response = $this->actingAs($this->admin)
        ->post(route('admin.mcp.tokens.store'), ['name' => 'Claude Code', 'access' => 'write', 'days' => 90])
        ->assertRedirect(route('admin.mcp.index'));

    $token = $response->getSession()->get('mcp_new_token');
    expect($token)->toStartWith(McpTokens::ACCESS_PREFIX);

    $connection = McpConnection::query()->sole();
    expect($connection->access_token_hash)->toBe(McpTokens::hash($token))
        ->and($connection->type)->toBe('token');

    [$me] = mcpTool($token, 'get_current_user');
    expect($me['roles'])->toBe(['admin']);

    // The screen with a connection and its activity on it - expiry date,
    // last used, the audit row - not only the empty state.
    $this->actingAs($this->admin)->get(route('admin.mcp.index'))
        ->assertOk()
        ->assertSee('Claude Code')
        ->assertSee('until '.now()->addDays(90)->toDateString())
        ->assertSee('get_current_user');
});

it('answers JSON-RPC protocol details correctly', function () {
    $token = mcpToken($this->admin);

    $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/initialized'], ['Authorization' => "Bearer {$token}"])
        ->assertStatus(202);

    mcpRpc($token, 'nope/nothing')->assertOk()->assertJsonPath('error.code', -32601);
    mcpRpc($token, 'tools/call', ['name' => 'drop_database'])->assertOk()->assertJsonPath('error.code', -32602);

    $this->getJson('/mcp')->assertStatus(405);
});
