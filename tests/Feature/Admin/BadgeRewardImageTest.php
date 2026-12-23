<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\Reward;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/*
| The optional uploaded image of a badge and of a reward: set in the panel, sent
| to the apps as `icon_url`, and null - never broken - without one.
*/

beforeEach(function () {
    foreach ([RoleSeeder::class, TaxonomySeeder::class, ExamCategorySeeder::class, GamificationSeeder::class] as $seeder) {
        $this->seed($seeder);
    }

    Storage::fake(config('media-library.disk_name'));
    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $this->badge = Badge::query()->active()->ordered()->firstOrFail();
    $this->reward = Reward::query()->active()->where('day_index', 1)->firstOrFail();

    $this->forms = [
        'badges' => [$this->badge, [
            'code' => $this->badge->code, 'name' => $this->badge->name, 'icon' => $this->badge->icon,
            'criteria_type' => $this->badge->criteria['type'], 'criteria_value' => $this->badge->target(), 'is_active' => '1',
        ]],
        'rewards' => [$this->reward, ['type' => $this->reward->type->value, 'day_index' => 1, 'coins' => 10, 'is_active' => '1']],
    ];
});

it('uploads, shows, replaces and removes the image in the panel, serving a small copy', function () {
    foreach ($this->forms as $screen => [$record, $form]) {
        foreach (['first.png', 'second.png'] as $file) {
            $this->actingAs($this->admin)
                ->put("/admin/{$screen}/{$record->id}", [...$form, 'icon_image' => UploadedFile::fake()->image($file, 1250, 1250)])
                ->assertSessionHasNoErrors()->assertRedirect("/admin/{$screen}");
        }

        $media = $record->fresh()->getMedia($record::ICON);
        expect($media)->toHaveCount(1)
            ->and($record->fresh()->iconUrl())->toContain($record::ICON_THUMB)
            ->and(getimagesize($media[0]->getPath($record::ICON_THUMB))[0])->toBe(384);

        $url = $record->fresh()->iconUrl();
        $this->get("/admin/{$screen}")->assertOk()->assertSee($url, false);
        $this->get("/admin/{$screen}/{$record->id}/edit")->assertOk()->assertSee($url, false)->assertSee('remove-icon');

        // Saving without a file keeps it.
        $this->put("/admin/{$screen}/{$record->id}", $form)->assertSessionHasNoErrors();
        expect($record->fresh()->iconUrl())->toBe($url);

        $this->delete("/admin/{$screen}/{$record->id}/icon")->assertRedirect();
        expect($record->fresh()->iconUrl())->toBeNull();
        $this->get("/admin/{$screen}/create")->assertOk();
    }
});

it('refuses an SVG or a file that is not a picture, and an editor', function () {
    foreach ($this->forms as $screen => [$record, $form]) {
        foreach ([UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>'), UploadedFile::fake()->create('x.pdf', 10)] as $file) {
            $this->actingAs($this->admin)->put("/admin/{$screen}/{$record->id}", [...$form, 'icon_image' => $file])->assertSessionHasErrors('icon_image');
        }

        $this->actingAs($this->editor)->delete("/admin/{$screen}/{$record->id}/icon")->assertForbidden();
        expect($record->fresh()->iconUrl())->toBeNull();
    }
});

it('sends the image to the apps as icon_url beside the emoji, and null without one', function () {
    $this->badge->addMedia(UploadedFile::fake()->image('b.png', 40, 40))->toMediaCollection(Badge::ICON);
    $this->reward->addMedia(UploadedFile::fake()->image('r.png', 40, 40))->toMediaCollection(Reward::ICON);
    $student = makeStudent();
    actingAsStudent($student);

    $badges = collect($this->getJson('/api/v1/me/badges')->assertOk()->json('data'))->keyBy('id');
    expect($badges[$this->badge->id]['icon_url'])->toBe($this->badge->fresh()->iconUrl())
        ->and($badges[$this->badge->id]['icon'])->toBe($this->badge->icon)
        ->and($badges->except($this->badge->id)->pluck('icon_url')->filter()->all())->toBe([]);

    $rewards = $this->getJson('/api/v1/rewards')->assertOk()->json('data');
    expect($rewards['today']['icon_url'])->toBe($this->reward->fresh()->iconUrl())
        ->and($rewards['cycle'][1]['icon_url'])->toBeNull();

    $this->postJson('/api/v1/rewards/daily/claim')->assertOk()->assertJsonPath('data.reward.icon_url', $this->reward->fresh()->iconUrl());
});
