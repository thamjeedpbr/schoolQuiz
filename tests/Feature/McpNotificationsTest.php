<?php

declare(strict_types=1);

use App\Models\DeviceToken;
use App\Models\Grade;
use App\Models\Mcp\McpConnection;
use App\Models\Mcp\McpToolCall;
use App\Models\PushBroadcast;
use App\Models\PushTemplate;
use App\Models\User;
use App\Services\Mcp\McpTokens;
use App\Support\PushCredentials;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
| AI connectors: writing, sending, scheduling and cancelling push notifications,
| and the saved templates.
*/

const NOTIFICATION_WRITES = [
    'save_notification_template', 'send_notification', 'schedule_notification',
    'send_scheduled_notification_now', 'cancel_notification',
];
const NOTIFICATION_READS = ['list_notification_templates', 'list_notifications'];

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->travelTo(CarbonImmutable::parse('2027-01-11 18:00'));
    PushCredentials::store(fakeServiceAccount(), null);
    fakeFcm();

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));

    foreach ([4 => 'class4', 7 => 'class7'] as $class => $token) {
        DeviceToken::query()->create(['user_id' => makeStudent($class)->account->id, 'token' => $token, 'platform' => 'android', 'locale' => 'ml']);
    }
});

/** @return array<string, mixed> */
function pushRpc(User $user, string $method, array $params = [], string $access = 'write'): array
{
    [$token, $hash] = McpTokens::make(McpTokens::ACCESS_PREFIX);

    McpConnection::query()->create([
        'user_id' => $user->id, 'name' => 'Test', 'type' => 'token', 'access' => $access,
        'token_prefix' => McpTokens::displayPrefix($token), 'access_token_hash' => $hash,
        'access_expires_at' => now()->addMonth(),
    ]);

    return test()->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => $params], ['Authorization' => "Bearer {$token}"])
        ->assertOk()->json('result');
}

/** @return array{0: array<string, mixed>, 1: bool} */
function pushTool(string $tool, array $args = [], ?User $user = null, string $access = 'write'): array
{
    $result = pushRpc($user ?? test()->admin, 'tools/call', ['name' => $tool, 'arguments' => $args], $access);

    return [json_decode($result['content'][0]['text'], true), (bool) $result['isError']];
}

/** @return array<string, array<string, mixed>> a call of each tool that would succeed for an administrator */
function notificationCalls(): array
{
    $waiting = PushBroadcast::query()->create([
        'title' => ['en' => 'T'], 'body' => ['en' => 'B'], 'status' => PushBroadcast::SCHEDULED, 'scheduled_at' => now()->addDay(),
    ]);
    $words = ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone'];

    return [
        'save_notification_template' => ['title_en' => 'Hi', 'body_en' => 'Play'],
        'send_notification' => $words,
        'schedule_notification' => [...$words, 'scheduled_at' => '2027-01-12T10:00'],
        'send_scheduled_notification_now' => ['id' => $waiting->id],
        'cancel_notification' => ['id' => $waiting->id],
        'list_notification_templates' => [],
        'list_notifications' => [],
    ];
}

it('hides the writing tools from a read-only connection, and refuses them', function () {
    $names = array_column(pushRpc($this->admin, 'tools/list', access: 'read')['tools'], 'name');
    expect($names)->toContain(...NOTIFICATION_READS)->and(array_intersect(NOTIFICATION_WRITES, $names))->toBe([]);

    $before = PushTemplate::query()->count();

    foreach (array_intersect_key(notificationCalls(), array_flip(NOTIFICATION_WRITES)) as $tool => $args) {
        [$result, $error] = pushTool($tool, $args, access: 'read');
        expect($error)->toBeTrue()->and($result['error'])->toContain('read-only');
    }

    expect(PushBroadcast::query()->sole()->status)->toBe(PushBroadcast::SCHEDULED)
        ->and(PushTemplate::query()->count())->toBe($before)
        ->and(fcmMessages())->toBe([]);
});

it('is for administrators only, as the panel screen is', function () {
    $before = PushTemplate::query()->count();

    foreach (notificationCalls() as $tool => $args) {
        [$result, $error] = pushTool($tool, $args, $this->editor);
        expect($error)->toBeTrue()->and($result['error'])->toContain('manage-settings');
    }

    expect(PushBroadcast::query()->sole()->status)->toBe(PushBroadcast::SCHEDULED)
        ->and(PushTemplate::query()->count())->toBe($before)
        ->and(fcmMessages())->toBe([]);
});

it('offers every tool to an administrator, and warns that sending cannot be undone', function () {
    $tools = collect(pushRpc($this->admin, 'tools/list')['tools'])->keyBy('name');

    foreach ([...NOTIFICATION_WRITES, ...NOTIFICATION_READS] as $name) {
        expect($tools)->toHaveKey($name);
    }

    foreach (['send_notification', 'send_scheduled_notification_now'] as $name) {
        expect($tools[$name]['description'])->toContain('CANNOT be taken back')->toContain('clearly asked')
            ->and($tools[$name]['annotations']['destructiveHint'])->toBeTrue();
    }
});

it('sends what the person said in one step, and says who got it', function () {
    [$result, $error] = pushTool('send_notification', [
        'title_ml' => 'എന്താ മോനൂസെ', 'body_ml' => 'ഒരു ഗെയിം കളിച്ചാലോ', 'audience' => 'everyone', 'destination' => 'daily_quiz',
    ]);

    expect($error)->toBeFalse()
        ->and($result['sent_to'])->toBe(['audience' => 'Everyone', 'families' => 2, 'devices' => 2])
        ->and($result['result'])->toContain('2 families')
        ->and(fcmMessages())->toHaveCount(2)
        ->and(fcmMessages()[0]['notification'])->toBe(['title' => 'എന്താ മോനൂസെ', 'body' => 'ഒരു ഗെയിം കളിച്ചാലോ'])
        ->and(fcmMessages()[0]['data']['destination'])->toBe('daily_quiz');

    $broadcast = PushBroadcast::query()->sole();
    expect($broadcast->sent_by)->toBe($this->admin->id)
        ->and(McpToolCall::query()->latest('id')->value('summary'))->toContain("#{$broadcast->id}", 'Everyone', '2 families');
});

it('sends a template, with anything sent beside it laid over, to the class it is told', function () {
    $template = PushTemplate::query()->where('key', 'daily_hot')->sole();
    $class4 = Grade::query()->where('number', 4)->value('id');

    [$result, $error] = pushTool('send_notification', [
        'template_id' => $template->id, 'body_ml' => 'വേഗം വാ!', 'audience' => 'everyone', 'grade_id' => $class4,
    ]);

    expect($error)->toBeFalse()
        ->and($result['sent_to'])->toMatchArray(['audience' => 'Class 4', 'families' => 1])
        ->and(fcmMessages())->toHaveCount(1)
        ->and(fcmMessages()[0]['token'])->toBe('class4')
        ->and(fcmMessages()[0]['notification'])->toBe(['title' => $template->title['ml'], 'body' => 'വേഗം വാ!'])
        ->and(fcmMessages()[0]['data']['destination'])->toBe('daily_quiz');

    $template->deactivate();
    expect(pushTool('send_notification', ['template_id' => $template->id, 'audience' => 'everyone'])[1])->toBeTrue()
        ->and(pushTool('send_notification', ['template_id' => 999999, 'audience' => 'everyone'])[1])->toBeTrue()
        ->and(fcmMessages())->toHaveCount(1);
});

it('does not send again when the same call is repeated', function () {
    $call = ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone'];

    pushTool('send_notification', $call);
    [$again, $error] = pushTool('send_notification', $call);

    expect($error)->toBeFalse()
        ->and($again['already_done'])->toBeTrue()
        ->and($again['note'])->toContain('NOT sent')
        ->and(PushBroadcast::query()->count())->toBe(1)
        ->and(fcmMessages())->toHaveCount(2);
});

it('says so when nobody gets it on a phone, because Firebase is not connected', function () {
    PushCredentials::forget();
    [$result] = pushTool('send_notification', ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone']);

    expect($result['result'])->toContain('Firebase is not connected')
        ->and($result['sent_to']['devices'])->toBe(0);
});

it('refuses what the panel\'s form refuses, and sends nothing', function (array $args, string $field) {
    [$result, $error] = pushTool('send_notification', $args);

    expect($error)->toBeTrue()
        ->and($result['errors'])->toHaveKey($field)
        ->and(PushBroadcast::query()->count())->toBe(0);
})->with([
    'no words' => [['audience' => 'everyone'], 'title_en'],
    'nobody named' => [['title_en' => 'Hi', 'body_en' => 'Play'], 'audience'],
    'too long' => [['title_en' => str_repeat('a', 66), 'body_en' => 'Play', 'audience' => 'everyone'], 'title_en'],
    'unknown screen' => [['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone', 'destination' => 'https://example.com'], 'destination'],
    'unknown account' => [['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'account', 'account' => 'nobody@example.com'], 'account'],
]);

it('refuses a field it does not know, rather than sending to more people than meant', function () {
    [$result, $error] = pushTool('send_notification', ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone', 'class' => 4]);

    expect($error)->toBeTrue()->and($result['error'])->toContain('class')->and(PushBroadcast::query()->count())->toBe(0);
});

it('shares the panel\'s limit a minute', function () {
    config(['quiz.push.sends_per_minute' => 1]);

    $this->actingAs($this->admin)->post('/admin/push/broadcasts', ['title_en' => 'From the panel', 'body_en' => 'x', 'audience' => 'everyone']);
    [$result, $error] = pushTool('send_notification', ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone']);

    expect($error)->toBeTrue()->and($result['error'])->toContain('Too many')->and(PushBroadcast::query()->count())->toBe(1);
});

it('schedules one, lists it, and cancels it', function () {
    [$made, $error] = pushTool('schedule_notification', [
        'title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone',
        'scheduled_at' => '2027-01-12T10:00', 'repeat' => 'weekly', 'repeat_until' => '2027-03-01',
    ]);
    $id = $made['notification']['id'];

    expect($error)->toBeFalse()
        ->and($made['notification'])->toMatchArray(['status' => 'scheduled', 'scheduled_at' => '2027-01-12T10:00:00+05:30', 'repeat' => 'weekly', 'repeat_until' => '2027-03-01'])
        ->and(fcmMessages())->toBe([]);

    [$list] = pushTool('list_notifications', access: 'read');
    expect(array_column($list['notifications'], 'id'))->toBe([$id])->and($list['total'])->toBe(1);

    expect(pushTool('schedule_notification', ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone', 'scheduled_at' => '2027-01-10T10:00'])[0]['errors'])
        ->toHaveKey('scheduled_at');

    [, $error] = pushTool('cancel_notification', ['id' => $id]);
    expect($error)->toBeFalse()->and(PushBroadcast::query()->find($id)->status)->toBe(PushBroadcast::CANCELLED)
        ->and(pushTool('cancel_notification', ['id' => $id])[1])->toBeTrue()
        ->and(pushTool('cancel_notification', ['id' => 999999])[1])->toBeTrue()
        ->and(pushTool('list_notifications', ['show' => 'sent'])[0]['notifications'][0]['status'])->toBe('cancelled');
});

it('sends a scheduled one now, once', function () {
    [$made] = pushTool('schedule_notification', [
        'title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone', 'scheduled_at' => '2027-01-12T10:00', 'repeat' => 'daily',
    ]);
    $id = $made['notification']['id'];

    [$sent, $error] = pushTool('send_scheduled_notification_now', ['id' => $id]);
    [$again, $refused] = pushTool('send_scheduled_notification_now', ['id' => $id]);

    expect($error)->toBeFalse()
        ->and($sent['sent_to']['families'])->toBe(2)
        ->and($sent['repeats'])->toStartWith('Yes')
        ->and($refused)->toBeTrue()
        ->and($again['error'])->toContain('already sent')
        ->and(fcmMessages())->toHaveCount(2)
        ->and(PushBroadcast::query()->find($id)->status)->toBe(PushBroadcast::SCHEDULED);
});

it('lists, adds and changes templates by the panel\'s rules', function () {
    [$play] = pushTool('list_notification_templates', ['moment' => 'play'], access: 'read');
    expect(array_unique(array_column($play['templates'], 'moment')))->toBe(['play'])
        ->and(pushTool('list_notification_templates', ['moment' => 'nonsense'])[1])->toBeTrue();

    [$made, $error] = pushTool('save_notification_template', ['title_ml' => 'വാ', 'body_ml' => 'കളിക്കാം', 'moment' => 'evening']);
    $template = PushTemplate::query()->findOrFail($made['template']['id']);

    expect($error)->toBeFalse()
        ->and($made['template'])->toMatchArray(['moment' => 'evening', 'destination' => 'home', 'is_active' => true])
        ->and($template->updated_by)->toBe($this->admin->id);

    // Only what was sent changes.
    pushTool('save_notification_template', ['id' => $template->id, 'is_active' => false]);
    expect($template->fresh())->is_active->toBeFalse()
        ->and($template->fresh()->title)->toBe(['ml' => 'വാ'])
        ->and($template->fresh()->moment->value)->toBe('evening');

    expect(pushTool('save_notification_template', ['title_en' => str_repeat('a', 66), 'body_en' => 'x'])[0]['errors'])->toHaveKey('title_en')
        ->and(pushTool('save_notification_template', ['id' => $template->id])[1])->toBeTrue()
        ->and(pushTool('save_notification_template', ['id' => 999999, 'title_en' => 'x'])[1])->toBeTrue()
        ->and(fcmMessages())->toBe([]);
});

it('never gives out the Firebase connection, only whether there is one', function () {
    pushTool('send_notification', ['title_en' => 'Hi', 'body_en' => 'Play', 'audience' => 'everyone']);
    $seen = json_encode([pushTool('list_notifications', ['show' => 'sent']), pushTool('list_notification_templates')]);

    expect(pushTool('list_notifications')[0]['firebase_connected'])->toBeTrue()
        ->and($seen)->not->toContain('school-quiz-test')
        ->and($seen)->not->toContain('iam.gserviceaccount.com')
        ->and($seen)->not->toContain('PRIVATE KEY');

    $names = array_column(pushRpc($this->admin, 'tools/list')['tools'], 'name');
    expect(array_filter($names, fn (string $n): bool => str_contains($n, 'firebase') || str_contains($n, 'credential')))->toBe([]);
});
