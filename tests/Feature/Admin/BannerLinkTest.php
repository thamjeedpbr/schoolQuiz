<?php

declare(strict_types=1);

use App\Enums\PushDestination;
use App\Models\Banner;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\User;
use App\Support\BannerLink;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->admin = User::factory()->admin()->create();
});

/** @param  array<string, mixed>  $with */
function postBanner(array $with): TestResponse
{
    return test()->actingAs(test()->admin)->post('/admin/banners', [
        'title' => ['en' => 'Tap me', 'ml' => ''],
        'order' => 0,
        'is_active' => '1',
        ...$with,
    ]);
}

/** @param  array<string, mixed>  $with */
function bannerGroup(array $with = [], bool $questions = true): QuestionGroup
{
    $group = QuestionGroup::factory()->create(['name' => 'Onam set', 'exam_category_id' => ExamCategory::defaultId(), ...$with]);

    if ($questions) {
        $group->questions()->attach(Question::factory()->create()->id, ['order' => 1]);
    }

    return $group;
}

it('offers every notification destination except those left out on purpose', function (): void {
    $left = array_map(fn (PushDestination $d): string => $d->value, BannerLink::NOT_OFFERED);

    expect([...BannerLink::keys(), ...$left])->toEqualCanonicalizing(array_column(PushDestination::cases(), 'value'))
        ->and(array_keys(array_merge(...array_values(BannerLink::grouped()))))->toEqualCanonicalizing(BannerLink::keys());
});

it('stores the path of a chosen screen, and shows the choice again', function (): void {
    foreach (BannerLink::keys() as $key) {
        $path = BannerLink::path(PushDestination::from($key), 7);
        expect(BannerLink::read($path))->toBe([$key, $key === 'question_group' ? 7 : null]);
    }

    // The address field is hidden, so what is left in it cannot fail the form.
    postBanner(['link_to' => 'daily_quiz', 'link_url' => 'nonsense'])->assertSessionHasNoErrors();
    $banner = Banner::query()->firstOrFail();

    expect($banner->link_url)->toBe('/app/play?daily=1');
    $this->getJson('/api/v1/banners')->assertJsonPath('data.0.link_url', '/app/play?daily=1');
    $this->get("/admin/banners/{$banner->id}/edit")->assertOk()->assertSee('value="daily_quiz" selected', false);
    $this->get('/admin/banners')->assertOk()->assertSee('Daily Quiz');
});

it('opens a question group', function (): void {
    $group = bannerGroup();

    postBanner(['link_to' => 'question_group'])->assertSessionHasErrors('question_group_id');
    postBanner(['link_to' => 'question_group', 'question_group_id' => $group->id])->assertSessionHasNoErrors();

    expect(Banner::query()->sole()->link_url)->toBe("/app/quizzes/{$group->id}");
    $this->get('/admin/banners')->assertSee('Question group: Onam set');
});

it('refuses a question group nobody could open', function (): void {
    $groups = [
        bannerGroup(questions: false),
        bannerGroup(['is_active' => false]),
        bannerGroup(['ends_at' => now()->subDay()]),
        bannerGroup(['exam_category_id' => ExamCategory::query()->whereKeyNot(ExamCategory::defaultId())->value('id')]),
    ];

    foreach ($groups as $group) {
        postBanner(['link_to' => 'question_group', 'question_group_id' => $group->id])->assertSessionHasErrors('question_group_id');
    }

    // Ends before the banner starts.
    $ending = bannerGroup(['ends_at' => now()->addDay()]);
    postBanner(['link_to' => 'question_group', 'question_group_id' => $ending->id, 'starts_at' => now()->addWeek()->format('Y-m-d\TH:i')])
        ->assertSessionHasErrors('question_group_id');

    expect(Banner::query()->count())->toBe(0);
});

it('still lets a banner be switched off after its question group has ended', function (): void {
    $group = bannerGroup(['ends_at' => now()->subDay()]);
    $banner = Banner::factory()->create(['link_url' => "/app/quizzes/{$group->id}", 'exam_category_id' => ExamCategory::defaultId()]);

    $this->actingAs($this->admin)->get("/admin/banners/{$banner->id}/edit")->assertSee('Onam set');
    $this->put("/admin/banners/{$banner->id}", [
        'title' => ['en' => 'Tap me'], 'order' => 0, 'is_active' => '0',
        'link_to' => 'question_group', 'question_group_id' => $group->id,
    ])->assertSessionHasNoErrors();

    expect($banner->fresh()->is_active)->toBeFalse()
        ->and($banner->fresh()->link_url)->toBe("/app/quizzes/{$group->id}");
});

it('takes a typed address, or no link at all', function (): void {
    postBanner(['link_to' => 'custom', 'link_url' => ''])->assertSessionHasErrors('link_url');
    postBanner(['link_to' => 'custom', 'link_url' => 'javascript:alert(1)'])->assertSessionHasErrors('link_url');
    postBanner(['link_to' => 'help_desk'])->assertSessionHasErrors('link_to');

    postBanner(['link_to' => 'custom', 'link_url' => 'https://example.com/offer'])->assertSessionHasNoErrors();
    $banner = Banner::query()->sole();
    expect($banner->link_url)->toBe('https://example.com/offer')
        ->and(BannerLink::read($banner->link_url))->toBe(['custom', null]);

    $this->put("/admin/banners/{$banner->id}", [
        'title' => ['en' => 'Tap me'], 'order' => 0, 'link_to' => '', 'link_url' => 'https://example.com/offer',
    ])->assertSessionHasNoErrors();
    expect($banner->fresh()->link_url)->toBeNull();
});

it('plays a named animation when tapped, and only one the apps can draw', function (): void {
    postBanner(['tap_animation' => 'fireworks'])->assertSessionHasErrors('tap_animation');
    postBanner(['link_to' => 'daily_quiz', 'tap_animation' => 'republic_day'])->assertSessionHasNoErrors();

    $banner = Banner::query()->sole();
    $this->getJson('/api/v1/banners')->assertJsonPath('data.0.tap_animation', 'republic_day');
    $this->get("/admin/banners/{$banner->id}/edit")->assertSee('Animation when tapped');

    $this->put("/admin/banners/{$banner->id}", ['title' => ['en' => 'Tap me'], 'order' => 0, 'tap_animation' => ''])->assertSessionHasNoErrors();
    expect($banner->fresh()->tap_animation)->toBeNull();
});
