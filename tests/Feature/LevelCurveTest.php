<?php

declare(strict_types=1);

use App\Actions\RecalculateLevel;
use App\Enums\ContentStatus;
use App\Enums\Medium;
use App\Models\Level;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/*
 * Auto level targets: the climb to an auto level costs
 * quiz.levels.auto_points_per_question points for every servable question pinned to the
 * level below it, and follows the bank as questions come and go.
 *
 * Seeded curve: 0, 100, 300, 600, 1000, ...
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    config(['quiz.levels.auto_points_per_question' => 5]);
});

function level(int $number): Level
{
    return Level::query()->where('level_number', $number)->firstOrFail();
}

function autoLevel(int $number): void
{
    level($number)->update(['points_auto' => true]);
}

/** @return Collection<int, Question> */
function pinToLevel(int $number, int $count, ?Medium $medium = Medium::Malayalam): Collection
{
    return Question::factory()->count($count)->inGrade(4)->subject('MATHS')
        ->create(['level_id' => level($number)->id, 'medium' => $medium]);
}

/** @return list<int> */
function curve(): array
{
    return Level::query()->orderBy('level_number')->pluck('points_required')->all();
}

it('leaves a curve with no auto level exactly as typed', function () {
    pinToLevel(1, 40);

    expect(curve())->toBe([
        0, 100, 300, 600, 1000, 1600, 2400, 3400, 4600, 6000,
        7600, 9400, 11400, 13600, 16000, 18600,
    ]);
});

it('sets an auto level from the questions pinned to the level below', function () {
    pinToLevel(1, 100);
    autoLevel(2);

    // 100 questions x 5 = 500. Level 3 keeps its 200 gap above level 2.
    expect(level(2)->points_required)->toBe(500)
        ->and(level(3)->points_required)->toBe(700)
        ->and(level(10)->points_required)->toBe(6400);
});

it('chains auto levels', function () {
    pinToLevel(1, 100);
    pinToLevel(2, 80);
    autoLevel(2);
    autoLevel(3);

    expect(level(2)->points_required)->toBe(500)
        ->and(level(3)->points_required)->toBe(900);
});

it('moves the target as questions are added, unpublished, unverified and deleted', function () {
    autoLevel(2);
    $questions = pinToLevel(1, 10);
    expect(level(2)->points_required)->toBe(50);

    pinToLevel(1, 4);
    expect(level(2)->points_required)->toBe(70);

    $questions[0]->forceFill(['status' => ContentStatus::Inactive])->save();
    expect(level(2)->points_required)->toBe(65);

    $questions[1]->forceFill(['verified_at' => null])->save();
    expect(level(2)->points_required)->toBe(60);

    $questions[2]->delete();
    expect(level(2)->points_required)->toBe(55);

    $questions[3]->update(['level_id' => level(5)->id]);
    expect(level(2)->points_required)->toBe(50);
});

it('counts drafts and unverified questions as nothing', function () {
    autoLevel(2);
    Question::factory()->count(3)->draft()->create(['level_id' => level(1)->id]);
    Question::factory()->count(3)->unverified()->create(['level_id' => level(1)->id]);

    // Nothing servable below: the manual value stands.
    expect(level(2)->points_required)->toBe(100);
});

it('counts one medium, plus any-medium questions, as one child would see them', function () {
    autoLevel(2);
    pinToLevel(1, 10, Medium::Malayalam);
    pinToLevel(1, 6, Medium::English);
    pinToLevel(1, 3, null);

    // A Malayalam child sees 13, an English child 9: the larger one sets it.
    expect(level(2)->points_required)->toBe(65);
});

it('falls back to the manual value while the level below is empty', function () {
    autoLevel(2);

    expect(level(2)->points_required)->toBe(100);

    pinToLevel(1, 2);
    expect(level(2)->points_required)->toBe(10);
});

it('recalculates once a bulk change inside a transaction commits', function () {
    autoLevel(2);

    DB::transaction(function () {
        pinToLevel(1, 20);
        pinToLevel(1, 20);
    });

    expect(level(2)->points_required)->toBe(200);
});

it('levels a student up against the auto target, and never back down', function () {
    autoLevel(2);
    pinToLevel(1, 10);                       // level 2 at 50 points

    $student = makeStudent(4);
    $student->forceFill(['points_total' => 60])->save();

    expect(app(RecalculateLevel::class)($student))->toBeTrue()
        ->and($student->refresh()->level)->toBe(2);

    pinToLevel(1, 30);                       // level 2 now at 200 points
    expect(level(2)->points_required)->toBe(200);

    app(RecalculateLevel::class)($student);
    expect($student->refresh()->level)->toBe(2);
});

it('saves the auto switch and manual points from the admin form', function () {
    $admin = User::factory()->admin()->create();
    pinToLevel(1, 30);

    $this->actingAs($admin)
        ->put(route('admin.levels.update', level(2)), [
            'level_number' => 2,
            'points_auto' => '1',
            'points_manual' => 120,
            'title' => ['ml' => 'പഠിതാവ്', 'en' => 'Learner'],
        ])
        ->assertRedirect(route('admin.levels.index'));

    $level = level(2);
    expect($level->points_auto)->toBeTrue()
        ->and($level->points_manual)->toBe(120)
        ->and($level->points_required)->toBe(150);

    $this->actingAs($admin)->get(route('admin.levels.index'))
        ->assertOk()
        ->assertSee('Auto - 30 questions below');
});
