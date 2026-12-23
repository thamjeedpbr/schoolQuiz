<?php

declare(strict_types=1);

use App\Enums\AppScreen;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\RoleSeeder;

/*
 * Which app screens cannot be screenshotted: chosen under System -> Settings,
 * read by the app from GET /app-config.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
});

/** What the form posts: 0 or 1 for every screen. */
function screenshotForm(AppScreen ...$blocked): array
{
    return [
        'show_answer_explanations' => '0',
        'screenshot_blocked' => collect(AppScreen::cases())
            ->mapWithKeys(fn (AppScreen $s): array => [$s->value => in_array($s, $blocked, true) ? '1' : '0'])
            ->all(),
    ];
}

it('blocks only the question screen until an administrator changes it', function () {
    $this->getJson('/api/v1/app-config')
        ->assertOk()
        ->assertJsonPath('data.screenshots.blocked', ['questions']);
});

it('tells the app the screens an administrator picked', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->get(route('admin.settings.index'))
        ->assertOk()
        ->assertSee('Screenshots in the app');

    $this->actingAs($admin)
        ->put(route('admin.settings.update'), screenshotForm(AppScreen::Questions, AppScreen::Profile))
        ->assertRedirect(route('admin.settings.index'));

    expect($this->getJson('/api/v1/app-config')->json('data.screenshots.blocked'))->toBe(['questions', 'profile']);
});

it('can allow screenshots everywhere', function () {
    $this->actingAs(User::factory()->admin()->create())
        ->put(route('admin.settings.update'), screenshotForm())
        ->assertRedirect();

    expect($this->getJson('/api/v1/app-config')->json('data.screenshots.blocked'))->toBe([]);
});

it('leaves the choice alone when the form does not send it, and refuses an unknown screen', function () {
    AppSettings::set(AppSettings::SCREENSHOT_BLOCKED_SCREENS, ['home']);
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)->put(route('admin.settings.update'), ['show_answer_explanations' => '1'])->assertRedirect();
    $this->actingAs($admin)->put(route('admin.settings.update'), [
        'show_answer_explanations' => '1',
        'screenshot_blocked' => ['nowhere' => '1'],
    ])->assertSessionHasErrors('screenshot_blocked');

    expect(AppSettings::screenshotBlockedScreens())->toBe([AppScreen::Home]);
});
