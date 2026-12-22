<?php

declare(strict_types=1);

use App\Actions\IssueStudentToken;
use App\Models\ExamCategory;
use App\Models\District;
use App\Models\Grade;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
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
        'phone' => '9847000101',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        ...registrationFields($school),
    ]);

    $response->assertCreated();
    expect($response)->toBeSuccessEnvelope();
    expect($response->json('data.token'))->toBeString();

    $account = User::query()->where('phone', '9847000101')->firstOrFail();
    $student = $account->students()->firstOrFail();

    expect($account->hasRole('student'))->toBeTrue()
        // Exactly one student, and it is the default.
        ->and($account->students()->count())->toBe(1)
        ->and($student->is_default)->toBeTrue()
        ->and($student->name)->toBe('MEERA')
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
        ...registrationFields(),
    ])->assertCreated();

    $account = User::query()->where('phone', '9847012345')->firstOrFail();

    expect($account->name)->toBe('RAJAN')
        ->and($account->students()->value('name'))->toBe('ANJALI');
});

it('refuses a registration with no student name', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Rajan',
        'phone' => '9847012346',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        ...registrationFields(),
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR')
        ->and($response->json('errors'))->toHaveKey('student_name')
        ->and(User::query()->where('phone', '9847012346')->exists())->toBeFalse();
});

it('refuses a sign-up with no school or gender', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Arjun',
        'student_name' => 'Arjun',
        'phone' => '9847011111',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR')
        ->and($response->json('errors'))->toHaveKeys(['district_id', 'sub_district_id', 'school_id', 'gender'])
        ->and(User::query()->where('phone', '9847011111')->exists())->toBeFalse();
});

it('takes a typed school name when the school is not in the list', function () {
    $school = School::factory()->create();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Arjun',
        'student_name' => 'Arjun',
        'phone' => '9847011112',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'school_name_other' => 'little flower lp school',
        'gender' => 'male',
    ])->assertCreated();

    $student = User::query()->where('phone', '9847011112')->firstOrFail()->students()->firstOrFail();

    expect($student->school_id)->toBeNull()
        ->and($student->school_name_other)->toBe('LITTLE FLOWER LP SCHOOL')
        ->and($student->sub_district_id)->toBe($school->sub_district_id)
        ->and($student->district_id)->toBe($school->district_id);
});

it('refuses a school outside the chosen sub-district, and a sub-district outside the district', function () {
    $school = School::factory()->create();

    $otherDistrict = District::query()->create([
        'state_id' => $school->state_id, 'code' => 'OTH', 'name_en' => 'Other', 'name_ml' => 'മറ്റ്',
    ]);
    $otherSub = SubDistrict::query()->create([
        'district_id' => $otherDistrict->id, 'code' => 'OTH1', 'name_en' => 'Other Sub', 'name_ml' => 'മറ്റ്',
    ]);
    $elsewhere = School::factory()->in($otherSub)->create();

    $payload = [
        'name' => 'Arjun', 'student_name' => 'Arjun', 'phone' => '9847011113',
        'password' => 'secret123', 'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'gender' => 'male',
    ];

    $this->postJson('/api/v1/auth/register', [...$payload, 'school_id' => $elsewhere->id])
        ->assertStatus(422)->assertJsonValidationErrors('school_id');

    $this->postJson('/api/v1/auth/register', [
        ...$payload,
        'sub_district_id' => $otherSub->id,
        'school_id' => $elsewhere->id,
    ])->assertStatus(422)->assertJsonValidationErrors('sub_district_id');
});

it('fills the district and sub-district from a school picked by search', function () {
    $school = School::factory()->create();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Arjun', 'student_name' => 'Arjun', 'phone' => '9847011115',
        'password' => 'secret123', 'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'school_id' => $school->id,
        'gender' => 'male',
    ])->assertCreated();

    $student = User::query()->where('phone', '9847011115')->firstOrFail()->students()->firstOrFail();

    expect($student->school_id)->toBe($school->id)
        ->and($student->sub_district_id)->toBe($school->sub_district_id);
});

it('requires a WhatsApp number and ignores an email at sign-up', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Nobody',
        'student_name' => 'Nobody',
        'email' => 'nobody@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        ...registrationFields(),
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
    expect($response->json('errors'))->toHaveKey('phone')->not->toHaveKey('email');

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Somebody',
        'student_name' => 'Somebody',
        'phone' => '9847011114',
        'email' => 'somebody@example.com',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        ...registrationFields(),
    ])->assertCreated();

    expect(User::query()->where('phone', '9847011114')->value('email'))->toBeNull();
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
    $token = app(IssueStudentToken::class)($student->account, $student);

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
    $nmms = ExamCategory::query()->where('code', 'NMMS')->value('id');

    // NMMS is classes 8-10 in the test seed: a switch into it names one of them.
    $switched = actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'exam_category_id' => $nmms,
        'grade_id' => Grade::query()->where('number', 8)->value('id'),
    ]);

    expect($switched->json('data.exam_category.code'))->toBe('NMMS')
        ->and($switched->json('data.exam_category_locked'))->toBeTrue();

    $reset = actingAsStudent($student->fresh())->patchJson("/api/v1/students/{$student->id}", [
        'exam_category_id' => null,
        'grade_id' => Grade::query()->where('number', 4)->value('id'),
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
    $token = app(IssueStudentToken::class)($account);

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
    $grade = Grade::query()->value('id');

    $register = fn (string $phone) => test()->postJson('/api/v1/auth/register', [
        'name' => 'Parent',
        'student_name' => 'Ammu',
        'phone' => $phone,
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $grade,
        ...registrationFields(),
    ]);

    $register('+91 98470-12345')->assertCreated();

    expect(User::query()->where('phone', '9847012345')->count())->toBe(1);

    foreach (['0091 9847012345', '09847012345', '9847012345'] as $variant) {
        $register($variant)->assertStatus(422);
    }
});

it('refuses a number that is not an Indian mobile', function (): void {
    $grade = Grade::query()->value('id');

    foreach (['1234567890', '12345', '+1 555 0100'] as $bad) {
        test()->postJson('/api/v1/auth/register', [
            'name' => 'Parent',
            'student_name' => 'Ammu',
            'phone' => $bad,
            'password' => 'secret123',
            'password_confirmation' => 'secret123',
            'grade_id' => $grade,
            ...registrationFields(),
        ])->assertStatus(422)->assertJsonPath('error_code', 'VALIDATION_ERROR');
    }
});

describe('adding an email from the profile', function () {
    beforeEach(function () {
        $this->account = makeStudent(4)->account;
        $this->account->update(['email' => null, 'phone' => '9847099999', 'password' => 'secret123']);
    });

    it('sets the email with the current password, and it then logs in', function () {
        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['email' => 'Parent@Example.com', 'current_password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('data.email', 'parent@example.com');

        $this->postJson('/api/v1/auth/login', ['login' => 'parent@example.com', 'password' => 'secret123'])
            ->assertOk();
    });

    it('refuses a wrong password and an email another account holds', function () {
        makeStudent(4)->account->update(['email' => 'taken@example.com']);

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['email' => 'new@example.com', 'current_password' => 'wrong'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['email' => 'taken@example.com', 'current_password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');

        expect($this->account->refresh()->email)->toBeNull();
    });

    it('removes the email only while a phone remains to sign in with', function () {
        $this->account->update(['email' => 'old@example.com']);

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['email' => null, 'current_password' => 'secret123'])
            ->assertOk();

        expect($this->account->refresh()->email)->toBeNull();

        $this->account->update(['email' => 'old@example.com', 'phone' => null]);

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['email' => null, 'current_password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('email');
    });
});
