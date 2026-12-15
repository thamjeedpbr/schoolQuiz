<?php

declare(strict_types=1);

use App\Models\Grade;
use App\Models\Student;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/* One account is one student: `quiz.subscription.max_students`. */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    $this->classFour = Grade::query()->where('number', 4)->value('id');
    $this->student = makeStudent(4);
    $this->account = $this->student->account;
});

it('refuses a second student, on a trial or a paid plan alike', function () {
    $response = actingAsAccount($this->account)->postJson('/api/v1/students', [
        'name' => 'Second', 'grade_id' => $this->classFour,
    ]);

    $response->assertStatus(409);
    expect($this->account->students()->count())->toBe(1);
});

it('sells every plan as one student, with no extra child to buy', function () {
    $plans = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'));

    expect($plans->pluck('included_students')->unique()->all())->toBe([1]);
});

it('keeps extra slots off whatever the setting says', function () {
    AppSettings::set('extra_students_enabled', true);

    expect(AppSettings::extraStudentsEnabled())->toBeFalse();
});

it('leaves a family that already has two children untouched', function () {
    $sibling = Student::factory()->forAccount($this->account)->inGrade(3)->create(['name' => 'Kiran']);

    expect(actingAsAccount($this->account)->getJson('/api/v1/students')->assertOk()->json('data'))->toHaveCount(2);

    actingAsStudent($sibling)->getJson('/api/v1/me/progress')->assertOk();
});

describe('registration in capital letters', function () {
    beforeEach(function () {
        $this->register = fn (array $overrides) => $this->postJson('/api/v1/auth/register', [
            'name' => 'reshma k', 'student_name' => 'ammu s.', 'email' => 'reshma@example.com',
            'password' => 'secret123', 'password_confirmation' => 'secret123',
            'grade_id' => $this->classFour, ...$overrides,
        ]);
    });

    it('stores names in capitals and leaves the password and email alone', function () {
        ($this->register)([])->assertCreated();

        $account = User::query()->where('email', 'reshma@example.com')->firstOrFail();

        expect($account->name)->toBe('RESHMA K')
            ->and($account->students()->value('name'))->toBe('AMMU S.')
            ->and(password_verify('secret123', $account->password))->toBeTrue();
    });

    it('refuses Malayalam', function (string $field) {
        $response = ($this->register)([$field => 'അമ്മു']);

        $response->assertStatus(422);
        expect($response->json('errors'))->toHaveKey($field);
    })->with(['name', 'student_name', 'school_name_other']);
});
