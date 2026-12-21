<?php

declare(strict_types=1);

use App\Models\School;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Accounts made before sign-up required a WhatsApp number, a gender and a school
 * are told what they lack, and can fill it in - the app holds them on a
 * "complete your profile" screen until both lists are empty.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

it('reports what an older account and its student lack', function () {
    $student = makeStudent(4, ['gender' => null, 'school_id' => null, 'school_name_other' => null, 'district_id' => null, 'sub_district_id' => null]);
    $student->account->update(['phone' => null, 'email' => 'old@example.com']);

    actingAsStudent($student)->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('data.profile_missing', ['phone'])
        ->assertJsonPath('data.students.0.profile_missing', ['gender', 'district', 'school']);
});

it('reports nothing for a complete one', function () {
    $school = School::factory()->create();
    $student = makeStudent(4, ['gender' => 'male', 'school_id' => $school->id]);
    $student->account->update(['phone' => '9847055501']);

    actingAsStudent($student)->getJson('/api/v1/auth/me')
        ->assertJsonPath('data.profile_missing', [])
        ->assertJsonPath('data.students.0.profile_missing', []);
});

it('counts a typed school name with its sub-district as complete', function () {
    $school = School::factory()->create();
    $student = makeStudent(4, ['gender' => 'female', 'school_id' => null]);

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'school_id' => null,
        'school_name_other' => 'Little Flower LP School',
    ])->assertOk()->assertJsonPath('data.profile_missing', []);
});

it('fills in the student details from the profile screen', function () {
    $school = School::factory()->create();
    $student = makeStudent(4, ['gender' => null, 'school_id' => null, 'district_id' => null, 'sub_district_id' => null]);

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'gender' => 'female',
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'school_id' => $school->id,
    ])->assertOk()->assertJsonPath('data.profile_missing', []);
});

it('refuses a school outside the chosen sub-district on update', function () {
    $student = makeStudent(4);
    $school = School::factory()->create();
    $other = School::factory()->in(
        App\Models\SubDistrict::query()->create(['district_id' => $school->district_id, 'code' => 'X1', 'name_en' => 'X', 'name_ml' => 'X']),
    )->create();

    actingAsStudent($student)->patchJson("/api/v1/students/{$student->id}", [
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'school_id' => $other->id,
    ])->assertStatus(422)->assertJsonValidationErrors('school_id');
});

describe('adding the WhatsApp number', function () {
    beforeEach(function () {
        $this->account = makeStudent(4)->account;
        $this->account->update(['phone' => null, 'email' => 'old@example.com', 'password' => 'secret123']);
    });

    it('sets an Indian number with the current password, and it then logs in', function () {
        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['phone' => '+91 98470 55502', 'current_password' => 'secret123'])
            ->assertOk()
            ->assertJsonPath('data.phone', '9847055502')
            ->assertJsonPath('data.profile_missing', []);

        $this->postJson('/api/v1/auth/login', ['login' => '9847055502', 'password' => 'secret123'])->assertOk();
    });

    it('refuses a non-Indian or taken number, and a wrong password', function () {
        makeStudent(4)->account->update(['phone' => '9847055503']);

        foreach (['5847055502', '12345', '9847055503'] as $bad) {
            actingAsAccount($this->account)
                ->patchJson('/api/v1/auth/me', ['phone' => $bad, 'current_password' => 'secret123'])
                ->assertStatus(422)->assertJsonValidationErrors('phone');
        }

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['phone' => '9847055504', 'current_password' => 'nope'])
            ->assertStatus(422)->assertJsonValidationErrors('current_password');

        expect($this->account->refresh()->phone)->toBeNull();
    });

    it('needs a verification proof when phone verification is on', function () {
        App\Support\AppSettings::set(App\Support\AppSettings::PHONE_VERIFICATION_METHOD, 'otp');

        actingAsAccount($this->account)
            ->patchJson('/api/v1/auth/me', ['phone' => '9847055505', 'current_password' => 'secret123'])
            ->assertStatus(422)->assertJsonValidationErrors('phone_verification');
    });
});

describe('the require-a-complete-profile switch', function () {
    beforeEach(function () {
        $this->student = makeStudent(4, ['gender' => null, 'school_id' => null, 'school_name_other' => null, 'district_id' => null, 'sub_district_id' => null]);
        $this->student->account->update(['phone' => null]);
    });

    it('lets an incomplete account learn while it is off', function () {
        actingAsStudent($this->student)->getJson('/api/v1/me/stats')->assertOk();
    });

    it('refuses learning endpoints with what is missing while it is on', function () {
        App\Support\AppSettings::set(App\Support\AppSettings::REQUIRE_COMPLETE_PROFILE, true);

        foreach (['/api/v1/feed/next', '/api/v1/me/stats', '/api/v1/leaderboards'] as $url) {
            $response = actingAsStudent($this->student)->getJson($url);

            $response->assertStatus(403);
            expect($response)->toBeErrorEnvelope('PROFILE_INCOMPLETE');
            expect($response->json('missing'))->toBe([
                'account' => ['phone'],
                'student' => ['gender', 'district', 'school'],
            ]);
        }
    });

    it('still lets an incomplete account fix itself, and reach the help desk', function () {
        App\Support\AppSettings::set(App\Support\AppSettings::REQUIRE_COMPLETE_PROFILE, true);
        $school = School::factory()->create();

        actingAsStudent($this->student)->getJson('/api/v1/auth/me')->assertOk();
        actingAsStudent($this->student)->getJson('/api/v1/catalog/districts')->assertOk();
        actingAsStudent($this->student)->getJson('/api/v1/support/tickets')->assertOk();

        actingAsStudent($this->student)->patchJson("/api/v1/students/{$this->student->id}", [
            'gender' => 'male',
            'district_id' => $school->district_id,
            'sub_district_id' => $school->sub_district_id,
            'school_id' => $school->id,
        ])->assertOk();

        // Only the number left now.
        actingAsStudent($this->student)->getJson('/api/v1/me/stats')
            ->assertStatus(403)->assertJsonPath('missing.student', []);

        $this->student->account->update(['password' => 'secret123']);
        actingAsStudent($this->student)
            ->patchJson('/api/v1/auth/me', ['phone' => '9847055510', 'current_password' => 'secret123'])
            ->assertOk();

        actingAsStudent($this->student)->getJson('/api/v1/me/stats')->assertOk();
    });

    it('is saved from the admin settings screen', function () {
        $admin = App\Models\User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'require_complete_profile' => '1',
        ])->assertRedirect();

        expect(App\Support\AppSettings::requireCompleteProfile())->toBeTrue();
    });
});
