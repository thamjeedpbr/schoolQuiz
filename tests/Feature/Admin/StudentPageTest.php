<?php

declare(strict_types=1);

use App\Enums\PhoneVerificationMethod;
use App\Enums\PhoneVerificationPurpose;
use App\Enums\RankPeriod;
use App\Enums\RankScope;
use App\Enums\SignInMethod;
use App\Models\Badge;
use App\Models\DailyUserStat;
use App\Models\PhoneVerification;
use App\Models\School;
use App\Models\SignIn;
use App\Models\Student;
use App\Models\User;
use App\Services\Ranking\LeaderboardBuilder;
use App\Support\AppSettings;
use App\Support\PeriodKey;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Str;

/**
 * The admin student page: when a child was last seen, how the family signs in
 * (the `sign_ins` log), their profile, summary and certificates.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
});

function studentPageScore(Student $student, int $points): void
{
    DailyUserStat::query()->updateOrCreate(
        ['student_id' => $student->id, 'stat_date' => PeriodKey::day(), 'subject_id' => 0],
        [
            'points' => $points, 'answered' => 12, 'correct' => 9, 'wrong' => 3,
            'student_grade_id' => (int) $student->grade_id,
            'exam_category_id' => (int) $student->exam_category_id,
            'school_id' => (int) $student->school_id,
            'sub_district_id' => (int) $student->sub_district_id,
            'district_id' => (int) $student->district_id,
            'state_id' => (int) $student->state_id,
        ],
    );
}

describe('the sign-in log', function () {
    it('records a password sign-in, and whether it was by email or phone', function () {
        $student = makeStudent(4);
        $student->account->update(['email' => 'mum@example.com', 'phone' => '9847022222', 'password' => 'secret123']);

        $this->postJson('/api/v1/auth/login', ['login' => 'mum@example.com', 'password' => 'secret123', 'device_name' => 'Pixel 7'])
            ->assertOk();
        $this->postJson('/api/v1/auth/login', ['login' => '9847022222', 'password' => 'secret123'])
            ->assertOk();

        $rows = SignIn::query()->where('user_id', $student->account->id)->orderBy('id')->get();

        expect($rows)->toHaveCount(2)
            ->and($rows[0]->method)->toBe(SignInMethod::PasswordEmail)
            ->and($rows[0]->device_name)->toBe('Pixel 7')
            ->and($rows[0]->student_id)->toBe($student->id)
            ->and($rows[0]->ip_address)->not->toBeNull()
            ->and($rows[1]->method)->toBe(SignInMethod::PasswordPhone)
            ->and($student->account->fresh()->last_active_at)->not->toBeNull();
    });

    it('records nothing for a wrong password', function () {
        $student = makeStudent(4);
        $student->account->update(['email' => 'mum@example.com', 'password' => 'secret123']);

        $this->postJson('/api/v1/auth/login', ['login' => 'mum@example.com', 'password' => 'nope'])
            ->assertUnauthorized();

        expect(SignIn::query()->count())->toBe(0);
    });

    it('records a WhatsApp phone sign-in as WhatsApp', function () {
        $student = makeStudent(4);
        $student->account->forceFill(['phone' => '9847011111'])->save();

        $proof = PhoneVerification::query()->create([
            'reference' => Str::random(48),
            'purpose' => PhoneVerificationPurpose::Login,
            'method' => PhoneVerificationMethod::Whatsapp,
            'phone' => '9847011111',
            'expires_at' => now()->addMinutes(10),
            'verified_at' => now(),
            'usable_until' => now()->addMinutes(10),
        ]);

        $this->postJson('/api/v1/auth/phone/login', ['reference' => $proof->reference])->assertOk();

        expect(SignIn::query()->sole()->method)->toBe(SignInMethod::Whatsapp);
    });

    it('prunes rows older than the retention window', function () {
        $account = makeStudent(4)->account;
        config(['quiz.sign_ins.retention_days' => 30]);

        SignIn::query()->create(['user_id' => $account->id, 'method' => SignInMethod::PasswordEmail])
            ->forceFill(['created_at' => now()->subDays(31)])->save();
        SignIn::query()->create(['user_id' => $account->id, 'method' => SignInMethod::PasswordPhone]);

        $this->artisan('model:prune', ['--model' => [SignIn::class]])->assertSuccessful();

        expect(SignIn::query()->pluck('method')->all())->toBe([SignInMethod::PasswordPhone]);
    });
});

describe('the student page', function () {
    it('shows last activity, how they sign in, profile and account', function () {
        $student = makeStudent(4, ['name' => 'Meera', 'gender' => 'female']);
        $student->forceFill(['last_active_at' => now()->subHours(3)])->save();
        $student->account->forceFill(['email' => 'mum@example.com', 'phone' => '9847022222'])->save();

        $badge = Badge::query()->firstOrFail();
        $student->badges()->attach($badge->id, ['progress' => 1, 'earned_at' => now()]);

        SignIn::query()->create([
            'user_id' => $student->account->id, 'student_id' => $student->id,
            'method' => SignInMethod::PhoneOtp, 'device_name' => 'Redmi Note', 'ip_address' => '203.0.113.9',
        ]);

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $student))
            ->assertOk()
            ->assertSee('Meera')
            ->assertSee('3 hours ago')
            ->assertSee('Phone OTP')
            ->assertSee('Redmi Note')
            ->assertSee('203.0.113.9')
            ->assertSee('mum@example.com')
            ->assertSee('9847022222')
            ->assertSee('Female')
            ->assertSee('Free trial')
            ->assertSee($badge->translate('name'));
    });

    it('renders for a student who has done nothing yet', function () {
        $student = makeStudent(4, ['name' => 'Newcomer']);

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $student))
            ->assertOk()
            ->assertSee('No sign-ins recorded yet')
            ->assertSee('Not in the top places of any board right now');
    });

    it('lists the certificates a student holds and draws each one', function () {
        $school = School::factory()->create(['name_en' => 'GUPS Kottooli']);
        $me = makeStudent(4, ['name' => 'Ammu', 'school_id' => $school->id]);
        studentPageScore($me, 500);

        foreach (range(1, 3) as $i) {
            studentPageScore(makeStudent(4, ['school_id' => $school->id]), 100 + $i);
        }

        app(LeaderboardBuilder::class)->build(RankScope::School, RankPeriod::Monthly, examCategoryId: (int) $me->exam_category_id);

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $me))
            ->assertOk()
            ->assertSee("This month's topper at GUPS Kottooli")
            ->assertSee(route('admin.users.certificate', [$me, 0]), false);

        $png = $this->actingAs($this->admin)->get(route('admin.users.certificate', [$me, 0]));
        $png->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->actingAs($this->admin)->get(route('admin.users.certificate', [$me, 9]))->assertNotFound();
    });

    it('hides certificates when they are switched off', function () {
        AppSettings::set(AppSettings::CERTIFICATES_ENABLED, false);
        $student = makeStudent(4);

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $student))
            ->assertOk()
            ->assertSee('Certificates are switched off');

        $this->actingAs($this->admin)->get(route('admin.users.certificate', [$student, 0]))->assertNotFound();
    });

    it('is not open to a signed-in student', function () {
        $student = makeStudent(4);

        $this->actingAs($student->account)
            ->get(route('admin.users.show', $student))
            ->assertForbidden();
    });
});

describe('the students list', function () {
    it('shows when each student was last active, and can sort by it', function () {
        $quiet = makeStudent(4, ['name' => 'Quiet One']);
        $busy = makeStudent(4, ['name' => 'Busy One']);
        $busy->forceFill(['last_active_at' => now()->subMinutes(5)])->save();
        $quiet->forceFill(['last_active_at' => now()->subDays(9)])->save();
        makeStudent(4, ['name' => 'Never Seen']);
        // Answered long ago but signed in an hour ago: active an hour ago.
        $signedIn = makeStudent(4, ['name' => 'Signed In']);
        $signedIn->forceFill(['last_active_at' => now()->subDays(20)])->save();
        $signedIn->account->forceFill(['last_active_at' => now()->subHour()])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.users.index', ['sort' => 'active']))
            ->assertOk()
            ->assertSee('Last active')
            ->assertSee('5 minutes ago')
            ->assertSeeInOrder(['Busy One', 'Signed In', 'Quiet One', 'Never Seen']);
    });
});
