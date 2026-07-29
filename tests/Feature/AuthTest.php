<?php

declare(strict_types=1);

use App\Models\Grade;
use App\Models\School;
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

it('registers a student who picked their school from the list', function () {
    $school = School::factory()->create();

    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Meera',
        'email' => 'meera@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'school_id' => $school->id,
    ]);

    $response->assertCreated();
    expect($response)->toBeSuccessEnvelope();
    expect($response->json('data.token'))->toBeString();

    $user = User::query()->where('email', 'meera@example.com')->firstOrFail();

    expect($user->hasRole('student'))->toBeTrue()
        ->and($user->profile)->not->toBeNull()
        // Geography is copied off the school so ranking never has to join.
        ->and($user->district_id)->toBe($school->district_id)
        ->and($user->state_id)->toBe($school->state_id)
        // Class 4 puts them on the LSS board.
        ->and($user->examCategory->code)->toBe('LSS');
});

it('registers a student with no school at all', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Arjun',
        'phone' => '9847012345',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ]);

    $response->assertCreated();

    $user = User::query()->where('phone', '9847012345')->firstOrFail();

    expect($user->school_id)->toBeNull()
        ->and($user->district_id)->toBeNull()
        ->and($user->examCategory->code)->toBe('LSS');
});

it('registers a student who typed a school name not in the list', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Fathima',
        'phone' => '9847099999',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'school_name_other' => 'St Marys LP School, Kanjirappally',
    ]);

    $response->assertCreated();

    expect(User::query()->where('phone', '9847099999')->value('school_name_other'))
        ->toBe('St Marys LP School, Kanjirappally');
});

it('rejects registration with neither email nor phone', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Nobody',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
    expect($response->json('errors'))->toHaveKeys(['email', 'phone']);
});

it('logs in with either an email address or a phone number', function () {
    User::factory()->student()->inGrade(4)->create([
        'email' => 'student@example.com',
        'phone' => '9847011111',
        'password' => 'secret123',
    ]);

    foreach (['student@example.com', '9847011111'] as $login) {
        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $login,
            'password' => 'secret123',
        ]);

        $response->assertOk();
        expect($response->json('data.token'))->toBeString();
    }
});

it('does not reveal whether an account exists when credentials fail', function () {
    User::factory()->student()->inGrade(4)->create([
        'email' => 'real@example.com',
        'password' => 'secret123',
    ]);

    $wrongPassword = $this->postJson('/api/v1/auth/login', [
        'login' => 'real@example.com', 'password' => 'nope',
    ]);
    $noSuchUser = $this->postJson('/api/v1/auth/login', [
        'login' => 'ghost@example.com', 'password' => 'nope',
    ]);

    expect($wrongPassword->json('message'))->toBe($noSuchUser->json('message'));
    expect($wrongPassword)->toBeErrorEnvelope('INVALID_CREDENTIALS');
});

it('refuses login for a suspended account', function () {
    User::factory()->student()->inGrade(4)->create([
        'email' => 'banned@example.com',
        'password' => 'secret123',
        'status' => 'suspended',
    ]);

    $response = $this->postJson('/api/v1/auth/login', [
        'login' => 'banned@example.com', 'password' => 'secret123',
    ]);

    $response->assertStatus(403);
    expect($response)->toBeErrorEnvelope('ACCOUNT_INACTIVE');
});

it('returns the current user with their class, school and exam category', function () {
    $school = School::factory()->create();
    $user = User::factory()->student()->inGrade(7)->atSchool($school)->create();

    $response = $this->actingAs($user)->getJson('/api/v1/auth/me');

    $response->assertOk();
    expect($response->json('data.exam_category.code'))->toBe('USS')
        ->and($response->json('data.grade.number'))->toBe(7)
        ->and($response->json('data.school.code'))->toBe($school->code);
});

it('revokes the token on logout', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $token = $user->createToken('test')->plainTextToken;

    $this->withHeader('Authorization', "Bearer {$token}")
        ->postJson('/api/v1/auth/logout')
        ->assertOk();

    // The guard caches the resolved user for the lifetime of the test container;
    // production gets a fresh container per request.
    $this->app['auth']->forgetGuards();

    $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized();
});

it('re-derives the exam category when a student moves up a class', function () {
    $user = User::factory()->student()->inGrade(4)->create();

    $response = $this->actingAs($user)->patchJson('/api/v1/me/profile', [
        'grade_id' => Grade::query()->where('number', 5)->value('id'),
    ]);

    $response->assertOk();
    expect($response->json('data.exam_category.code'))->toBe('USS');
});

it('lets a student switch exam category and switch back to automatic', function () {
    $user = User::factory()->student()->inGrade(4)->create();
    $nmms = App\Models\ExamCategory::query()->where('code', 'NMMS')->value('id');

    $switched = $this->actingAs($user)->patchJson('/api/v1/me/profile', [
        'exam_category_id' => $nmms,
    ]);

    expect($switched->json('data.exam_category.code'))->toBe('NMMS')
        ->and($switched->json('data.exam_category_locked'))->toBeTrue();

    $reset = $this->actingAs($user->fresh())->patchJson('/api/v1/me/profile', [
        'exam_category_id' => null,
    ]);

    expect($reset->json('data.exam_category.code'))->toBe('LSS')
        ->and($reset->json('data.exam_category_locked'))->toBeFalse();
});

it('updates geography when a student changes school', function () {
    $first = School::factory()->create();
    $second = School::factory()->create();

    $user = User::factory()->student()->inGrade(4)->atSchool($first)->create();

    $this->actingAs($user)->patchJson('/api/v1/me/profile', ['school_id' => $second->id])
        ->assertOk();

    expect($user->fresh()->district_id)->toBe($second->district_id);
});
