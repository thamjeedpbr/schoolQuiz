<?php

declare(strict_types=1);

use App\Actions\EvaluateBadges;
use App\Models\Badge;
use App\Models\Level;
use App\Models\Student;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/* The big badges: opened by finishing level 15, then unlocked by points. */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->student = makeStudent(4);
});

function standing(Student $student, int $level, int $points): Student
{
    $student->forceFill(['level' => $level, 'points_total' => $points])->save();

    return $student->fresh();
}

/** @return list<string> */
function earnedCodes(Student $student): array
{
    return app(EvaluateBadges::class)($student)->pluck('code')->all();
}

it('seeds a curve long enough to finish level 15', function () {
    expect((int) Level::query()->max('level_number'))->toBeGreaterThan(15);
});

it('does not unlock on points alone', function () {
    expect(earnedCodes(standing($this->student, 15, 99999)))->not->toContain('SUPER_HERO');
});

it('does not unlock on the level alone', function () {
    expect(earnedCodes(standing($this->student, 16, 19999)))->not->toContain('SUPER_HERO');
});

it('unlocks the moment both are met, and announces it once', function () {
    $student = standing($this->student, 16, 23000);

    expect(earnedCodes($student))->toContain('SUPER_HERO', 'RACING_CAR')->not->toContain('POLICE_CAR')
        ->and(earnedCodes($student))->toBe([]);
});

it('counts standing on level 15 as finished when the curve ends there', function () {
    Level::query()->where('level_number', '>', 15)->delete();

    expect(earnedCodes(standing($this->student, 15, 20000)))->toContain('SUPER_HERO');
});

it('tells the app what is locked and what each one needs', function () {
    $badge = fn (): array => collect(actingAsStudent($this->student)->getJson('/api/v1/me/badges')->assertOk()->json('data'))
        ->firstWhere('code', 'SUPER_HERO');

    expect($badge())->toMatchArray(['target' => 20000, 'after_level' => 15, 'locked' => true, 'earned' => false]);

    standing($this->student, 16, 100);
    expect($badge()['locked'])->toBeFalse();
});

it('hides a retired badge, except from a child who earned it', function () {
    $streak = Badge::query()->create([
        'code' => 'OLD_STREAK', 'name' => ['en' => 'Old streak', 'ml' => 'പഴയത്'], 'icon' => '🔥',
        'criteria' => ['type' => 'daily_streak', 'value' => 7], 'order' => 99, 'is_active' => false,
    ]);

    $codes = fn (): array => collect(actingAsStudent($this->student)->getJson('/api/v1/me/badges')->json('data'))->pluck('code')->all();

    expect($codes())->not->toContain('OLD_STREAK');

    $this->student->badges()->attach($streak->id, ['progress' => 7, 'earned_at' => now()]);

    expect($codes())->toContain('OLD_STREAK');
});
