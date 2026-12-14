<?php

declare(strict_types=1);

use App\Models\Grade;
use App\Models\School;
use App\Models\Student;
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

it('creates an account and its first student in one step', function () {
    $school = School::factory()->create();

    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Meera',
        'student_name' => 'Meera',
        'email' => 'meera@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'school_id' => $school->id,
    ]);

    $response->assertCreated();
    expect($response)->toBeSuccessEnvelope();
    expect($response->json('data.token'))->toBeString();

    $account = User::query()->where('email', 'meera@example.com')->firstOrFail();
    $student = $account->students()->firstOrFail();

    expect($account->hasRole('student'))->toBeTrue()
        // Exactly one student, and it is the default.
        ->and($account->students()->count())->toBe(1)
        ->and($student->is_default)->toBeTrue()
        ->and($student->name)->toBe('Meera')
        // Geography is copied off the school so ranking never has to join.
        ->and($student->district_id)->toBe($school->district_id)
        ->and($student->state_id)->toBe($school->state_id)
        // Class 4 puts them on the LSS board.
        ->and($student->examCategory->code)->toBe('LSS');
});

it('names the first student separately when a parent registers for a child', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Rajan',                 // the parent
        'student_name' => 'Anjali',        // the child
        'phone' => '9847012345',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ])->assertCreated();

    $account = User::query()->where('phone', '9847012345')->firstOrFail();

    expect($account->name)->toBe('Rajan')
        ->and($account->students()->value('name'))->toBe('Anjali');
});

it('refuses a registration with no student name', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Rajan',
        'phone' => '9847012346',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR')
        ->and($response->json('errors'))->toHaveKey('student_name')
        ->and(User::query()->where('phone', '9847012346')->exists())->toBeFalse();
});

it('registers with no school at all', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Arjun',
        'student_name' => 'Arjun',
        'phone' => '9847011111',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ])->assertCreated();

    $student = User::query()->where('phone', '9847011111')->firstOrFail()->students()->firstOrFail();

    expect($student->school_id)->toBeNull()
        ->and($student->district_id)->toBeNull()
        ->and($student->examCategory->code)->toBe('LSS');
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
    $account = makeStudent(4)->account;
    $account->update(['email' => 'student@example.com', 'phone' => '9847022222', 'password' => 'secret123']);

    foreach (['student@example.com', '9847022222'] as $login) {
        $response = $this->postJson('/api/v1/auth/login', [
            'login' => $login,
            'password' => 'secret123',
        ]);

        $response->assertOk();
        expect($response->json('data.token'))->toBeString();
    }
});

it('returns a token already bound to the default student', function () {
    $student = makeStudent(4, ['name' => 'Anjali']);
    $student->account->update(['email' => 'one@example.com', 'password' => 'secret123']);

    $response = $this->postJson('/api/v1/auth/login', [
        'login' => 'one@example.com', 'password' => 'secret123',
    ]);

    // A one-child account can start answering with no extra round trip.
    expect($response->json('data.student.id'))->toBe($student->id)
        ->and($response->json('data.student.name'))->toBe('Anjali')
        ->and($response->json('data.user.students'))->toHaveCount(1);
});

it('does not reveal whether an account exists when credentials fail', function () {
    $account = makeStudent(4)->account;
    $account->update(['email' => 'real@example.com', 'password' => 'secret123']);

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
    $account = makeStudent(4)->account;
    $account->update(['email' => 'banned@example.com', 'password' => 'secret123', 'status' => 'suspended']);

    $response = $this->postJson('/api/v1/auth/login', [
        'login' => 'banned@example.com', 'password' => 'secret123',
    ]);

    $response->assertStatus(403);
    expect($response)->toBeErrorEnvelope('ACCOUNT_INACTIVE');
});

it('returns the account with its children', function () {
    $school = School::factory()->create();
    $student = makeStudent(7, ['school_id' => $school->id]);

    $response = actingAsStudent($student)->getJson('/api/v1/auth/me');

    $response->assertOk();
    expect($response->json('data.students.0.exam_category.code'))->toBe('USS')
        ->and($response->json('data.students.0.grade.number'))->toBe(7)
        ->and($response->json('data.students.0.school.code'))->toBe($school->code);
});

it('revokes the token on logout', function () {
    $student = makeStudent(4);
    $token = app(App\Actions\IssueStudentToken::class)($student->account, $student);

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
    $student = makeStudent(4);

    $response = actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'grade_id' => Grade::query()->where('number', 5)->value('id'),
    ]);

    $response->assertOk();
    expect($response->json('data.exam_category.code'))->toBe('USS');
});

it('lets a student switch exam category and switch back to automatic', function () {
    $student = makeStudent(4);
    $nmms = App\Models\ExamCategory::query()->where('code', 'NMMS')->value('id');

    $switched = actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'exam_category_id' => $nmms,
    ]);

    expect($switched->json('data.exam_category.code'))->toBe('NMMS')
        ->and($switched->json('data.exam_category_locked'))->toBeTrue();

    $reset = actingAsStudent($student->fresh())->patchJson("/api/v1/students/{$student->id}", [
        'exam_category_id' => null,
    ]);

    expect($reset->json('data.exam_category.code'))->toBe('LSS')
        ->and($reset->json('data.exam_category_locked'))->toBeFalse();
});

it('updates geography when a student changes school', function () {
    $first = School::factory()->create();
    $second = School::factory()->create();

    $student = makeStudent(4, ['school_id' => $first->id]);

    actingAsStudent($student)
        ->patchJson("/api/v1/students/{$student->id}", ['school_id' => $second->id])
        ->assertOk();

    expect($student->fresh()->district_id)->toBe($second->district_id);
});

it('refuses to act for a student without choosing one', function () {
    $account = makeStudent(4)->account;

    // An account-level token can list children, but not answer as one.
    $token = app(App\Actions\IssueStudentToken::class)($account);

    $response = $this->withHeader('Authorization', "Bearer {$token}")
        ->getJson('/api/v1/feed/next');

    expect($response)->toBeErrorEnvelope('NO_STUDENT_SELECTED');
});

describe('the student in an auth response is complete', function () {
    /**
     * StudentResource renders relations with whenLoaded, so an unloaded student
     * serialises without its class, school or exam category. The app reads that
     * payload straight into its header, where a missing class reads as "no class
     * set" for a child who has one.
     */
    it('includes class, school and exam category on login', function () {
        $student = makeStudent(6);
        $student->account->forceFill(['email' => 'family@example.com', 'password' => 'secret123'])->save();

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => 'family@example.com',
            'password' => 'secret123',
        ]);

        $response->assertOk();

        expect($response->json('data.student.grade.number'))->toBe(6)
            ->and($response->json('data.student'))->toHaveKeys(['grade', 'school', 'exam_category']);
    });

    it('matches the students nested on the account', function () {
        $student = makeStudent(4);
        $student->account->forceFill(['email' => 'same@example.com', 'password' => 'secret123'])->save();

        $response = $this->postJson('/api/v1/auth/login', [
            'login' => 'same@example.com',
            'password' => 'secret123',
        ]);

        // The same student, reached two ways, must not have two different shapes.
        expect(array_keys($response->json('data.student')))
            ->toEqualCanonicalizing(array_keys($response->json('data.user.students.0')));
    });
});

/**
 * The same mobile written four ways is one account, not four. The uniqueness
 * rule compares strings, so normalisation is what actually enforces it.
 */
it('treats +91, 0091, a leading zero and bare digits as the same number', function (): void {
    $grade = App\Models\Grade::query()->value('id');

    $register = fn (string $phone) => test()->postJson('/api/v1/auth/register', [
        'name' => 'Parent',
        'student_name' => 'Ammu',
        'phone' => $phone,
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $grade,
    ]);

    $register('+91 98470-12345')->assertCreated();

    expect(App\Models\User::query()->where('phone', '9847012345')->count())->toBe(1);

    foreach (['0091 9847012345', '09847012345', '9847012345'] as $variant) {
        $register($variant)->assertStatus(422);
    }
});

it('refuses a number that is not an Indian mobile', function (): void {
    $grade = App\Models\Grade::query()->value('id');

    foreach (['1234567890', '12345', '+1 555 0100'] as $bad) {
        test()->postJson('/api/v1/auth/register', [
            'name' => 'Parent',
            'student_name' => 'Ammu',
            'phone' => $bad,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'grade_id' => $grade,
        ])->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');
    }
});
