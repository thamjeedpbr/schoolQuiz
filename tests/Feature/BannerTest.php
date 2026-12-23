<?php

declare(strict_types=1);

use App\Enums\BannerLayout;
use App\Models\Banner;

it('serves active banners in display order', function (): void {
    Banner::factory()->create(['order' => 2, 'title' => ['en' => 'Second', 'ml' => 'രണ്ട്']]);
    Banner::factory()->create(['order' => 1, 'title' => ['en' => 'First', 'ml' => 'ഒന്ന്']]);

    $response = $this->getJson('/api/v1/banners');

    $response->assertOk();
    expect($response->json('data.*.title'))->toBe(['First', 'Second']);
});

it('is public - the home screen draws its furniture before the student loads', function (): void {
    Banner::factory()->create();

    $this->getJson('/api/v1/banners')->assertOk()->assertJsonCount(1, 'data');
});

it('hides banners that are off, not yet started, or finished', function (): void {
    Banner::factory()->inactive()->create();
    Banner::factory()->upcoming()->create();
    Banner::factory()->expired()->create();

    $this->getJson('/api/v1/banners')->assertOk()->assertJsonCount(0, 'data');
});

it('answers an empty list rather than an error when there is nothing to promote', function (): void {
    $this->getJson('/api/v1/banners')
        ->assertOk()
        ->assertJson(['success' => true, 'data' => []]);
});

it('resolves the wording to the requested language', function (): void {
    Banner::factory()->create([
        'title' => ['en' => 'Challenge your brain', 'ml' => 'ബുദ്ധി പരീക്ഷിക്കൂ'],
    ]);

    $this->getJson('/api/v1/banners', ['Accept-Language' => 'ml'])
        ->assertOk()
        ->assertJsonPath('data.0.title', 'ബുദ്ധി പരീക്ഷിക്കൂ');

    $this->getJson('/api/v1/banners', ['Accept-Language' => 'en'])
        ->assertJsonPath('data.0.title', 'Challenge your brain');
});

/**
 * The card is drawn by the app in the house palette. A payload that could carry
 * a colour is a payload that can make the home screen look like a different
 * product - so the absence of these keys is the guarantee, not a convention.
 *
 * `layout` is the one key about how it is drawn, and it is not styling: two
 * named modes the app implements itself. Nothing here sets a colour, a size or a
 * position, and that is what this list is guarding.
 */
it('never sends styling to the client', function (): void {
    Banner::factory()->create();

    $banner = $this->getJson('/api/v1/banners')->json('data.0');

    expect(array_keys($banner))->toBe([
        'id', 'tag', 'title', 'subtitle', 'cta_label', 'link_url', 'layout', 'image_url', 'tap_animation',
    ]);
});

it('defaults to the house card', function (): void {
    Banner::factory()->create();

    $this->getJson('/api/v1/banners')->assertJsonPath('data.0.layout', 'card');
});

/**
 * A full-image banner with no picture is an empty box on the home screen. The
 * app is told `card` instead, so the heading somebody typed is at least shown.
 */
it('downgrades a full-image banner that has no picture', function (): void {
    Banner::factory()->create(['layout' => BannerLayout::Image]);

    $this->getJson('/api/v1/banners')->assertJsonPath('data.0.layout', 'card');
});
