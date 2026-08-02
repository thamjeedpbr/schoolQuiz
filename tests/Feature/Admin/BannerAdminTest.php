<?php

declare(strict_types=1);

use App\Models\Banner;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->admin = User::factory()->admin()->create();
});

it('creates a banner with an illustration', function (): void {
    Storage::fake('public');

    $this->actingAs($this->admin)
        ->post('/admin/banners', [
            'tag' => ['en' => 'Daily challenge', 'ml' => ''],
            'title' => ['en' => 'Challenge your brain!', 'ml' => 'ബുദ്ധി പരീക്ഷിക്കൂ!'],
            'subtitle' => ['en' => 'Earn 50 points', 'ml' => ''],
            'cta_label' => ['en' => 'Start now', 'ml' => ''],
            'link_url' => '/app/play',
            'order' => 0,
            'is_active' => '1',
            'image' => UploadedFile::fake()->image('brain.png'),
        ])
        ->assertRedirect('/admin/banners');

    $banner = Banner::query()->firstOrFail();

    expect($banner->translate('title'))->toBe('Challenge your brain!')
        ->and($banner->imageUrl())->not->toBeNull();
});

it('rejects a link that is neither an in-app path nor a real URL', function (): void {
    $this->actingAs($this->admin)
        ->post('/admin/banners', [
            'title' => ['en' => 'Nope', 'ml' => ''],
            'link_url' => 'javascript:alert(1)',
            'order' => 0,
        ])
        ->assertSessionHasErrors('link_url');

    expect(Banner::query()->count())->toBe(0);
});

it('refuses a run that ends before it starts', function (): void {
    $this->actingAs($this->admin)
        ->post('/admin/banners', [
            'title' => ['en' => 'Backwards', 'ml' => ''],
            'order' => 0,
            'starts_at' => '2026-09-01T00:00',
            'ends_at' => '2026-08-01T00:00',
        ])
        ->assertSessionHasErrors('ends_at');
});

it('drops the illustration without touching the rest of the banner', function (): void {
    Storage::fake('public');

    $banner = Banner::factory()->create();
    $banner->addMedia(UploadedFile::fake()->image('brain.png'))->toMediaCollection(Banner::IMAGE);

    $this->actingAs($this->admin)
        ->delete("/admin/banners/{$banner->id}/image")
        ->assertRedirect();

    expect($banner->fresh()?->imageUrl())->toBeNull()
        ->and($banner->fresh()?->translate('title'))->toBe('Challenge your brain!');
});

it('keeps a student out of the banner screens', function (): void {
    $student = User::factory()->create();
    $student->assignRole('student');

    $this->actingAs($student)->get('/admin/banners')->assertForbidden();
});
