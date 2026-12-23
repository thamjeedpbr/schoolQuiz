<?php

declare(strict_types=1);

use App\Enums\DevicePlatform;
use App\Models\DeviceToken;
use App\Models\SignIn;
use App\Models\StudentAccessToken;
use App\Models\User;
use App\Support\ClientDevice;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Str;

/**
 * What the family is signed in on - kept current from every request, and shown on
 * the admin student page.
 */
const ANDROID_APP = [
    'User-Agent' => 'Dart/3.14 (dart:io)',
    'X-Device-Platform' => 'android',
    'X-Device-Brand' => 'samsung',
    'X-Device-Model' => 'SM-A145F',
    'X-Device-OS-Version' => '14',
    'X-App-Version' => '1.0.12',
];

const CHROME_ON_WINDOWS = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/142.0.0.0 Safari/537.36';

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->student = makeStudent(4);
    $this->account = $this->student->account;
});

it('records the device on the sign-in log', function () {
    $this->account->update(['email' => 'mum@example.com', 'password' => 'secret123']);

    $this->postJson('/api/v1/auth/login', ['login' => 'mum@example.com', 'password' => 'secret123'], ANDROID_APP)->assertOk();

    expect(SignIn::query()->sole()->clientDevice()->title())->toBe('Samsung SM-A145F');
});

it('keeps a signed-in device current through an app update', function () {
    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ANDROID_APP)->assertOk();
    $token = StudentAccessToken::query()->sole();
    expect($token->clientDevice()->appVersion)->toBe('1.0.12')
        ->and($token->ip_address)->not->toBeNull();

    $this->getJson('/api/v1/auth/me', [...ANDROID_APP, 'X-App-Version' => '1.0.13'])->assertOk();
    expect($token->fresh()->clientDevice()->appVersion)->toBe('1.0.13');
});

it('does not lose the details to a request that carries none', function () {
    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ANDROID_APP)->assertOk();

    StudentAccessToken::query()->sole()
        ->rememberDevice(ClientDevice::of(DevicePlatform::Android), request());

    expect(StudentAccessToken::query()->sole()->clientDevice()->model)->toBe('SM-A145F');
});

it('leaves no token behind after signing out', function () {
    actingAsStudent($this->student)->postJson('/api/v1/auth/logout', [], ANDROID_APP)->assertOk();

    expect(StudentAccessToken::query()->count())->toBe(0);
});

it('saves the details with the push token, tied to the sign-in', function () {
    actingAsStudent($this->student)
        ->postJson('/api/v1/devices', ['token' => 'fcm-1', 'platform' => 'android'], ANDROID_APP)
        ->assertOk();

    $push = DeviceToken::query()->sole();

    expect($push->personal_access_token_id)->toBe(StudentAccessToken::query()->sole()->id)
        ->and($push->clientDevice()->details())->toBe(['Android 14', 'App 1.0.12'])
        ->and($push->ip_address)->not->toBeNull();
});

it('replaces the push token of the same sign-in, and no other', function () {
    DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'tablet', 'platform' => 'android']);

    actingAsStudent($this->student)->postJson('/api/v1/devices', ['token' => 'before-update', 'platform' => 'android'])->assertOk();
    $this->postJson('/api/v1/devices', ['token' => 'after-update', 'platform' => 'android'])->assertOk();
    // Another sign-in on the account keeps its own.
    actingAsStudent($this->student)->postJson('/api/v1/devices', ['token' => 'browser', 'platform' => 'web'])->assertOk();

    expect(DeviceToken::query()->orderBy('id')->pluck('token')->all())->toBe(['tablet', 'after-update', 'browser']);
});

it('deletes expired sign-ins nightly, and keeps their push registration', function () {
    actingAsStudent($this->student)
        ->postJson('/api/v1/devices', ['token' => 'fcm-1', 'platform' => 'android'], ANDROID_APP)->assertOk();
    $expired = StudentAccessToken::query()->sole();
    $expired->forceFill(['created_at' => now()->subMinutes(config('sanctum.expiration'))->subDays(2)])->save();

    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ANDROID_APP)->assertOk();
    $current = StudentAccessToken::query()->whereKeyNot($expired->id)->sole();
    $current->forceFill(['created_at' => now()->subMinutes(config('sanctum.expiration'))->addDay()])->save();

    $event = collect(app(Schedule::class)->events())
        ->sole(fn ($event): bool => str_contains((string) $event->command, 'sanctum:prune-expired'));
    expect($event->expression)->toBe('55 3 * * *');

    // Exactly as scheduled, options included.
    $this->artisan('sanctum:prune-expired'.Str::after($event->command, 'sanctum:prune-expired'))->assertSuccessful();

    expect(StudentAccessToken::query()->pluck('id')->all())->toBe([$current->id])
        ->and(DeviceToken::query()->sole()->personal_access_token_id)->toBeNull();
});

it('shows each device on the student page with its icon and details', function () {
    actingAsStudent($this->student)
        ->postJson('/api/v1/devices', ['token' => 'fcm-1', 'platform' => 'android'], ANDROID_APP)->assertOk();
    actingAsStudent($this->student)
        ->getJson('/api/v1/auth/me', ['User-Agent' => CHROME_ON_WINDOWS])->assertOk();
    DeviceToken::query()->create(['user_id' => $this->account->id, 'token' => 'iphone', 'platform' => 'ios']);

    $this->flushHeaders();

    $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.users.show', $this->student))
        ->assertOk()
        ->assertSee('Samsung SM-A145F')
        ->assertSee('Android 14 · App 1.0.12')
        ->assertSee('Notifications on')
        ->assertSee('Chrome on Windows')
        ->assertSee('aria-label="Android app"', false)
        ->assertSee('aria-label="iOS app"', false)
        ->assertSee('aria-label="Web browser"', false)
        // Push tokens are credentials, not details.
        ->assertDontSee('fcm-1');
});

it('shows which apps each child is signed in on in the students list', function () {
    $sibling = makeStudent(4);

    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ANDROID_APP)->assertOk();
    $this->travel(1)->minutes();
    // Two browsers are still one icon, and the last used app comes first.
    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ['User-Agent' => CHROME_ON_WINDOWS])->assertOk();
    actingAsStudent($this->student)->getJson('/api/v1/auth/me', ['User-Agent' => CHROME_ON_WINDOWS])->assertOk();

    expect($this->student->appPlatforms()->all())->toBe([DevicePlatform::Web, DevicePlatform::Android])
        ->and($sibling->appPlatforms()->all())->toBe([]);

    $this->flushHeaders();

    $html = $this->actingAs(User::factory()->admin()->create())
        ->get(route('admin.users.index'))
        ->assertOk()
        ->assertSeeInOrder(['aria-label="Web browser"', 'aria-label="Android app"'], false)
        ->assertSee('Not signed in on a known app')
        ->getContent();

    expect(substr_count($html, 'aria-label="Web browser"'))->toBe(1);
});
