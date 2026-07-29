<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Models\Grade;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->classFour = Grade::query()->where('number', 4)->value('id');
});

it('offers both mediums for the registration dropdown', function () {
    $response = $this->getJson('/api/v1/catalog/mediums');

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope();

    expect($response->json('data'))->toBe([
        ['value' => 'ml', 'label' => 'Malayalam', 'native_label' => 'മലയാളം'],
        ['value' => 'en', 'label' => 'English', 'native_label' => 'English'],
    ]);
});

it('registers a student in the medium they picked', function (string $medium) {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Anjali',
        'email' => "anjali.{$medium}@example.com",
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'medium_preference' => $medium,
    ]);

    $response->assertCreated();
    expect($response->json('data.user.medium_preference'))->toBe($medium);
})->with(['ml', 'en']);

it('defaults to Malayalam when no medium is chosen', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Default',
        'email' => 'default@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ])->assertCreated();

    expect(User::query()->where('email', 'default@example.com')->first()->medium_preference)
        ->toBe(Medium::Malayalam);
});

it('rejects a medium that is not offered', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Bad',
        'email' => 'bad@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'medium_preference' => 'hi',
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
});

it('renders content in the medium the student registered with', function () {
    $malayalam = User::factory()->student()->inGrade(4)->create(['medium_preference' => 'ml']);
    $english = User::factory()->student()->inGrade(4)->create(['medium_preference' => 'en']);

    $inMalayalam = $this->actingAs($malayalam)->getJson('/api/v1/catalog/subjects');
    $inEnglish = $this->actingAs($english)->getJson('/api/v1/catalog/subjects');

    $nameFor = fn ($response, string $code) => collect($response->json('data'))
        ->firstWhere('code', $code)['name'];

    expect($nameFor($inMalayalam, 'MATHS'))->toBe('ഗണിതം')
        ->and($nameFor($inEnglish, 'MATHS'))->toBe('Mathematics');
});

it('switches the content language when the student changes medium', function () {
    $user = User::factory()->student()->inGrade(4)->create(['medium_preference' => 'ml']);

    $this->actingAs($user)
        ->patchJson('/api/v1/me/profile', ['medium_preference' => 'en'])
        ->assertOk();

    $response = $this->actingAs($user->fresh())->getJson('/api/v1/catalog/subjects');

    expect(collect($response->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('Mathematics');
});
