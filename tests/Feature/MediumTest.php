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
    expect($response->json('data.student.medium_preference'))->toBe($medium);
})->with(['ml', 'en']);

it('defaults to Malayalam when no medium is chosen', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Default',
        'email' => 'default@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ])->assertCreated();

    expect(User::query()->where('email', 'default@example.com')->first()->students()->first()->medium_preference)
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

it('does not re-label the interface for the child medium', function () {
    $malayalam = makeStudent(4, ['medium_preference' => 'ml']);
    $english = makeStudent(4, ['medium_preference' => 'en']);

    $nameFor = fn ($response, string $code) => collect($response->json('data'))
        ->firstWhere('code', $code)['name'];

    $inMalayalam = actingAsStudent($malayalam)->getJson('/api/v1/catalog/subjects');
    $inEnglish = actingAsStudent($english)->getJson('/api/v1/catalog/subjects');

    // The medium chooses which QUESTIONS a child gets, and nothing else. Letting
    // it drive labels too meant switching child re-labelled the whole app around
    // them - subjects, level titles, badge names. The chrome sits still.
    expect($nameFor($inMalayalam, 'MATHS'))->toBe($nameFor($inEnglish, 'MATHS'));
});

it('lets the device ask for the interface language', function () {
    $student = makeStudent(4, ['medium_preference' => 'en']);

    $inMalayalam = actingAsStudent($student)
        ->getJson('/api/v1/catalog/subjects', ['Accept-Language' => 'ml-IN,ml;q=0.9']);

    // Accept-Language still works: it is a device-wide choice, and unlike the
    // medium it does not swing when a parent switches to another child.
    expect(collect($inMalayalam->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('ഗണിതം');
});

it('defaults the interface to English when nothing is asked for', function () {
    $student = makeStudent(4, ['medium_preference' => 'ml']);

    $response = actingAsStudent($student)->getJson('/api/v1/catalog/subjects');

    expect(collect($response->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('Mathematics');
});

it('still serves questions in the child own medium', function () {
    // The half that must keep working: the medium is about the question bank.
    $malayalam = makeStudent(4, ['medium_preference' => 'ml']);

    App\Models\Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->medium(App\Enums\Medium::Malayalam)->withOptions()->create();
    App\Models\Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->medium(App\Enums\Medium::English)->withOptions()->create();

    for ($i = 0; $i < 4; $i++) {
        $response = actingAsStudent($malayalam)->getJson('/api/v1/feed/next');

        if ($response->status() !== 200) {
            break;
        }

        expect($response->json('data.0.medium'))->toBe('ml');
    }
});
