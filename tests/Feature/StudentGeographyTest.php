<?php

declare(strict_types=1);

use App\Models\District;
use App\Models\School;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * Where a student sits geographically, and why it matters: school,
 * sub-district, district and state are four of the seven ranking scopes, and a
 * student with nulls is simply absent from three of them.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

it('takes geography from the school when there is one', function (): void {
    $school = School::factory()->create();
    $student = makeStudent(4, ['school_id' => $school->id]);

    expect($student->refresh())
        ->sub_district_id->toBe($school->sub_district_id)
        ->district_id->toBe($school->district_id)
        ->state_id->toBe($school->state_id);
});

/**
 * The gap this closes. A child whose school is not in the master list types its
 * name, and used to end up with no geography at all - quietly dropped from the
 * district and sub-district boards for good.
 */
it('keeps a chosen district when the school is not in the list', function (): void {
    $district = District::query()->firstOrFail();

    $student = makeStudent(4, [
        'school_id' => null,
        'school_name_other' => 'A school nobody has added yet',
        'district_id' => $district->id,
    ]);

    expect($student->refresh())
        ->district_id->toBe($district->id)
        ->state_id->toBe($district->state_id);
});

it('fills the district in from a chosen sub-district', function (): void {
    $sub = SubDistrict::query()->with('district')->firstOrFail();

    $student = makeStudent(4, [
        'school_id' => null,
        'sub_district_id' => $sub->id,
    ]);

    expect($student->refresh())
        ->sub_district_id->toBe($sub->id)
        ->district_id->toBe($sub->district_id)
        ->state_id->toBe($sub->district->state_id);
});

/** A school is a fact; a hand-picked district is a guess that can disagree. */
it('lets the school override a district that contradicts it', function (): void {
    $school = School::factory()->create();
    $other = District::query()->where('id', '!=', $school->district_id)->firstOrFail();

    $student = makeStudent(4, [
        'school_id' => $school->id,
        'district_id' => $other->id,
    ]);

    expect($student->refresh()->district_id)->toBe($school->district_id);
});

it('clears geography when the school is removed and nothing replaces it', function (): void {
    $school = School::factory()->create();
    $student = makeStudent(4, ['school_id' => $school->id]);

    $student->update(['school_id' => null, 'district_id' => null, 'sub_district_id' => null]);

    expect($student->refresh())
        ->district_id->toBeNull()
        ->sub_district_id->toBeNull()
        ->state_id->toBeNull();
});

it('accepts the district and sub-district at registration', function (): void {
    $subDistrict = SubDistrict::query()->firstOrFail();
    $district = $subDistrict->district;
    $grade = App\Models\Grade::query()->where('number', 4)->firstOrFail();

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Reshma Nair',
        'student_name' => 'Ananya',
        'phone' => '9847000601',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $grade->id,
        'school_name_other' => 'Little Flower UP School',
        'district_id' => $district->id,
        'sub_district_id' => $subDistrict->id,
        'dob' => '2016-04-02',
        'gender' => 'female',
    ])->assertCreated();

    $student = Student::query()->where('name', 'Ananya')->firstOrFail();

    expect($student->district_id)->toBe($district->id)
        ->and($student->state_id)->toBe($district->state_id)
        ->and($student->dob?->toDateString())->toBe('2016-04-02')
        ->and($student->gender)->toBe('female');
});

it('rejects a district that does not exist', function (): void {
    $account = User::factory()->create();
    $account->assignRole('student');

    actingAsAccount($account)
        ->postJson('/api/v1/students', [
            'name' => 'Nope',
            'grade_id' => App\Models\Grade::query()->value('id'),
            'district_id' => 999999,
        ])
        ->assertStatus(422);
});

it('accepts only male or female as a gender', function (): void {
    $account = User::factory()->create();
    $account->assignRole('student');
    $grade = App\Models\Grade::query()->where('number', 4)->firstOrFail();

    actingAsAccount($account)
        ->postJson('/api/v1/students', [
            'name' => 'Kiran',
            'grade_id' => $grade->id,
            'gender' => 'other',
        ])
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'VALIDATION_ERROR')
        ->assertJsonStructure(['errors' => ['gender']]);
});
