<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\DeviceToken;
use App\Models\Grade;
use App\Models\PushBroadcast;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\Announcement;
use App\Notifications\BadgeEarned;
use App\Support\PushCredentials;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Http;

/** A throwaway service account with a real key, so the JWT really gets signed. */
function fakeServiceAccount(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);

    return (string) json_encode([
        'type' => 'service_account',
        'project_id' => 'school-quiz-test',
        'private_key_id' => 'abc',
        'private_key' => $pem,
        'client_email' => 'push@school-quiz-test.iam.gserviceaccount.com',
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]);
}

/** Google's token endpoint answers; FCM answers with whatever the test hands it. */
function fakeFcm(Closure|array|null $send = null): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => $send ?? Http::response(['name' => 'projects/school-quiz-test/messages/1']),
    ]);
}

/** @return list<array<string, mixed>> the FCM messages sent, in order */
function fcmMessages(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'fcm.googleapis.com'))
        ->map(fn (array $pair): array => $pair[0]->data()['message'])
        ->values()
        ->all();
}

function pushBadge(): Badge
{
    return Badge::query()->create([
        'code' => 'push-test',
        'name' => ['ml' => 'തുടക്കം', 'en' => 'Getting started'],
        'description' => ['ml' => 'ആദ്യ ഉത്തരം', 'en' => 'Your first answer'],
        'icon' => 'star',
        'criteria' => ['type' => 'total_answered', 'value' => 1],
        'order' => 1,
        'is_active' => true,
    ]);
}

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config(['quiz.push.web_link' => 'https://hywill.in/app/notifications']);

    $this->student = makeStudent(4);
    $this->account = $this->student->account;
});

describe('devices', function () {
    it('remembers the language the app registered in', function () {
        actingAsStudent($this->student)
            ->withHeader('Accept-Language', 'ml-IN,ml;q=0.9')
            ->postJson('/api/v1/devices', ['token' => 'tok-ml', 'platform' => 'android'])
            ->assertOk();

        expect(DeviceToken::query()->where('token', 'tok-ml')->value('locale'))->toBe('ml');
    });
});

describe('automatic pushes', function () {
    it('sends nothing, and still fills the inbox, while Firebase is not connected', function () {
        fakeFcm();
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'a', 'platform' => 'android']);

        $this->account->notify(new BadgeEarned($this->student, pushBadge()));

        Http::assertNothingSent();
        expect($this->account->notifications()->count())->toBe(1);
    });

    it('pushes a badge to the account android and web devices, each in its own language', function () {
        PushCredentials::store(fakeServiceAccount(), null);
        fakeFcm();

        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'phone', 'platform' => 'android', 'locale' => 'ml']);
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'browser', 'platform' => 'web', 'locale' => 'en']);
        // No iOS app yet: registered, never sent to.
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'iphone', 'platform' => 'ios']);

        $this->account->notify(new BadgeEarned($this->student, pushBadge()));

        $messages = collect(fcmMessages())->keyBy('token');
        $inbox = $this->account->notifications()->sole();

        expect($messages->keys()->sort()->values()->all())->toBe(['browser', 'phone'])
            ->and($messages['phone']['notification']['title'])->toBe('പുതിയ ബാഡ്ജ്!')
            ->and($messages['browser']['notification']['title'])->toBe('New badge!')
            // A tap opens the very inbox entry, for the right child.
            ->and($messages['phone']['data']['notification_id'])->toBe($inbox->id)
            ->and($messages['phone']['data']['student_id'])->toBe((string) $this->student->id)
            ->and($messages['phone']['data']['type'])->toBe('badge_earned')
            ->and($messages['browser']['webpush']['fcm_options']['link'])->toBe('https://hywill.in/app/notifications')
            // Only the devices it went to are marked as pushed to.
            ->and(DeviceToken::query()->whereNotNull('last_push_at')->orderBy('id')->pluck('token')->all())->toBe(['phone', 'browser']);

        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'projects/school-quiz-test/messages:send')
            && $r->hasHeader('Authorization', 'Bearer ya29.test'));
    });

    it('carries no colour or layout in the payload', function () {
        PushCredentials::store(fakeServiceAccount(), null);
        fakeFcm();
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'phone', 'platform' => 'android']);

        $this->account->notify(new BadgeEarned($this->student, pushBadge()));

        expect(json_encode(fcmMessages()))->not->toContain('color')->not->toContain('colour');
    });

    it('forgets a device FCM says is gone, and keeps one refused for another reason', function () {
        PushCredentials::store(fakeServiceAccount(), null);

        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'uninstalled', 'platform' => 'android']);
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'fine', 'platform' => 'web']);

        fakeFcm(fn (HttpRequest $r) => $r->data()['message']['token'] === 'uninstalled'
            ? Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404)
            : Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Invalid JSON payload']], 400));

        $this->account->notify(new BadgeEarned($this->student, pushBadge()));

        expect(DeviceToken::query()->pluck('token')->all())->toBe(['fine']);
    });

    it('tries again when FCM is unavailable, without resending what went through', function () {
        PushCredentials::store(fakeServiceAccount(), null);
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'flaky', 'platform' => 'android']);
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'steady', 'platform' => 'android']);

        $flakyCalls = 0;
        fakeFcm(function (HttpRequest $r) use (&$flakyCalls) {
            if ($r->data()['message']['token'] === 'flaky' && ++$flakyCalls === 1) {
                return Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE']], 503);
            }

            return Http::response(['name' => 'ok']);
        });

        $this->account->notify(new BadgeEarned($this->student, pushBadge()));

        $tokens = collect(fcmMessages())->pluck('token')->countBy()->all();

        expect($tokens)->toBe(['flaky' => 2, 'steady' => 1])
            ->and(DeviceToken::query()->count())->toBe(2);
    });
});

describe('the admin screen', function () {
    beforeEach(function () {
        $this->admin = User::factory()->admin()->create();
    });

    it('is for administrators only', function () {
        $editor = User::factory()->create();
        $editor->assignRole('content_editor');

        $this->actingAs($editor)->get('/admin/push')->assertForbidden();
        $this->actingAs($this->admin)->get('/admin/push')->assertOk()->assertSee('Not connected');
    });

    it('refuses something that is not a service-account key', function () {
        $this->actingAs($this->admin)
            ->put('/admin/push/credentials', ['credentials_json' => '{"apiKey": "AIza..."}'])
            ->assertSessionHasErrors('credentials_json');

        expect(PushCredentials::ready())->toBeFalse();
    });

    it('stores the key encrypted and checks it with Google', function () {
        fakeFcm();
        $json = fakeServiceAccount();

        $this->actingAs($this->admin)
            ->put('/admin/push/credentials', ['credentials_json' => $json])
            ->assertSessionHasNoErrors();

        $stored = (string) json_encode(Setting::query()->where('key', PushCredentials::SETTING)->value('value'));

        expect(PushCredentials::ready())->toBeTrue()
            ->and($stored)->not->toContain('PRIVATE KEY')
            ->and(PushCredentials::serviceAccount()['project_id'])->toBe('school-quiz-test');

        Http::assertSent(fn (HttpRequest $r): bool => str_contains($r->url(), 'oauth2.googleapis.com'));

        $this->actingAs($this->admin)->get('/admin/push')
            ->assertSee('school-quiz-test')
            ->assertDontSee('PRIVATE KEY');

        $this->actingAs($this->admin)->delete('/admin/push/credentials');

        expect(PushCredentials::ready())->toBeFalse();
    });

    it('sends to the families in one class, to their inbox and their devices', function () {
        PushCredentials::store(fakeServiceAccount(), null);
        fakeFcm();

        $classSeven = makeStudent(7);
        DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'class4', 'platform' => 'android']);
        DeviceToken::query()->create(['user_id' => $classSeven->account->id, 'token' => 'class7', 'platform' => 'android']);

        $this->actingAs($this->admin)->post('/admin/push/broadcasts', [
            'title_en' => 'LSS mock test',
            'title_ml' => 'എൽഎസ്എസ് മാതൃകാ പരീക്ഷ',
            'body_en' => 'Tomorrow at 7 pm.',
            'audience' => 'everyone',
            'grade_id' => Grade::query()->where('number', 4)->value('id'),
        ])->assertSessionHasNoErrors()->assertRedirect('/admin/push');

        $broadcast = PushBroadcast::query()->sole();

        expect(collect(fcmMessages())->pluck('token')->all())->toBe(['class4'])
            ->and($this->account->notifications()->count())->toBe(1)
            ->and($classSeven->account->notifications()->count())->toBe(0)
            ->and($this->admin->notifications()->count())->toBe(0)
            ->and($broadcast->status)->toBe(PushBroadcast::SENT)
            ->and($broadcast->accounts)->toBe(1)
            ->and($broadcast->devices)->toBe(1)
            ->and($broadcast->delivered)->toBe(1);

        /** @var DatabaseNotification $row */
        $row = $this->account->notifications()->sole();
        expect($row->type)->toBe(Announcement::class);

        // And the app's inbox reads it like any other notification.
        actingAsStudent($this->student)
            ->getJson('/api/v1/notifications', ['Accept-Language' => 'ml'])
            ->assertOk()
            ->assertJsonPath('data.0.type', 'announcement')
            ->assertJsonPath('data.0.title', 'എൽഎസ്എസ് മാതൃകാ പരീക്ഷ')
            // No Malayalam message was written: the English one stands in.
            ->assertJsonPath('data.0.body', 'Tomorrow at 7 pm.');
    });

    it('sends to one account found by phone or email', function () {
        fakeFcm();
        $other = makeStudent(4);

        $this->actingAs($this->admin)->post('/admin/push/broadcasts', [
            'title_en' => 'Test',
            'body_en' => 'Hello',
            'audience' => 'account',
            'account' => $this->account->email,
        ])->assertSessionHasNoErrors();

        expect($this->account->notifications()->count())->toBe(1)
            ->and($other->account->notifications()->count())->toBe(0);

        $this->actingAs($this->admin)->post('/admin/push/broadcasts', [
            'title_en' => 'Test',
            'body_en' => 'Hello',
            'audience' => 'account',
            'account' => 'nobody@example.com',
        ])->assertSessionHasErrors('account');
    });

    it('needs a title and a message in at least one language', function () {
        $this->actingAs($this->admin)->post('/admin/push/broadcasts', [
            'audience' => 'everyone',
        ])->assertSessionHasErrors(['title_en', 'body_en']);

        expect(PushBroadcast::query()->count())->toBe(0);
    });
});
