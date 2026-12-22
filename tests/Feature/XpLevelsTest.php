<?php

declare(strict_types=1);

use App\Actions\RecalculateLevel;
use App\Enums\ContentStatus;
use App\Models\Level;
use App\Models\Question;
use App\Models\Student;
use App\Models\User;
use App\Services\Levels\LevelLadder;
use App\Services\Scoring\XpCalculator;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Collection;
use Illuminate\Testing\TestResponse;

/*
 * Levels climb on XP, against thresholds only an administrator moves, on a
 * ladder with no top. Points stay with the leaderboards.
 *
 * Seeded ladder: 0, 100, 300, 600, 1000, 1600, 2400, 3400, ... 18600 (level 16).
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->student = makeStudent(4);
    // Joined long ago, so a question going live now is new to them.
    $this->student->forceFill(['created_at' => now()->subYear()])->save();
});

function xpRung(int $number): Level
{
    return Level::query()->inExamCategory(null)->where('level_number', $number)->firstOrFail();
}

/** @return Collection<int, Question> */
function xpBank(int $count, ?int $level = null, bool $new = false): Collection
{
    $questions = Question::factory()->count($count)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['level_id' => $level === null ? null : xpRung($level)->id]);

    if (! $new) {
        Question::query()->whereKey($questions->modelKeys())->update(['first_live_at' => now()->subMonths(6)]);
    }

    return $questions;
}

function xpAnswer(Student $student, string $query = '', bool $correct = true): TestResponse
{
    $id = actingAsStudent($student)->getJson('/api/v1/feed/next'.$query)->assertOk()->json('data.0.id');
    $question = Question::query()->with('options')->findOrFail($id);

    return actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', $correct)->id],
    ])->assertOk();
}

describe('the ladder', function () {
    it('does not move a level when questions are added below it', function () {
        $this->student->forceFill(['xp_total' => 3500, 'level' => 8])->save();
        $before = Level::query()->orderBy('id')->pluck('xp_required')->all();

        xpBank(30, level: 3, new: true);
        xpBank(30, level: 5, new: true);

        $standing = actingAsStudent($this->student)->getJson('/api/v1/me/progress')->json('data.level');

        expect(Level::query()->orderBy('id')->pluck('xp_required')->all())->toBe($before)
            ->and($standing)->toMatchArray(['number' => 8, 'title' => xpRung(8)->translate('title'), 'xp_into_level' => 100, 'xp_to_next' => 1100]);
    });

    it('never runs out of levels', function () {
        AppSettings::set(AppSettings::LEVEL_ENDLESS_STEP, 1000);
        $ladder = LevelLadder::for(null);

        expect($ladder->levelFor(18600))->toBe(16)
            ->and($ladder->levelFor(19599))->toBe(16)
            ->and($ladder->levelFor(19600))->toBe(17)
            ->and($ladder->levelFor(28600))->toBe(26)
            ->and($ladder->xpFor(26))->toBe(28600);

        $this->student->forceFill(['xp_total' => 28700])->save();

        expect(app(RecalculateLevel::class)($this->student))->toBeTrue()
            ->and($this->student->refresh()->level)->toBe(26);

        $journey = actingAsStudent($this->student)->getJson('/api/v1/me/journey')->assertOk()->json('data');

        expect($journey['level'])->toMatchArray(['number' => 26, 'title' => null, 'xp_to_next' => 900, 'is_max' => false])
            ->and(array_column($journey['levels'], 'number'))->toBe(range(1, 29));
    });

    it('serves the unpinned bank to a student past the last named level', function () {
        xpBank(1);
        $this->student->forceFill(['xp_total' => 50000, 'level' => 28])->save();

        xpAnswer($this->student);
    });

    it('keeps a student on the level they hold when it is made dearer', function () {
        $this->student->forceFill(['xp_total' => 650, 'level' => 4])->save();
        xpRung(4)->update(['xp_required' => 900]);

        expect(app(RecalculateLevel::class)($this->student))->toBeFalse()
            ->and($this->student->refresh()->level)->toBe(4);

        $journey = actingAsStudent($this->student)->getJson('/api/v1/me/journey')->json('data');

        // Their own level's title and the true distance to level 5 (1000).
        expect($journey['level'])->toMatchArray(['title' => xpRung(4)->translate('title'), 'xp_into_level' => 0, 'xp_to_next' => 350])
            ->and(collect($journey['levels'])->firstWhere('number', 4)['xp_to_unlock'])->toBe(0);
    });

    it('refuses a rung out of order in the panel', function () {
        $admin = User::factory()->admin()->create();
        $save = fn (int $xp) => $this->actingAs($admin)->put(route('admin.levels.update', xpRung(3)), [
            'level_number' => 3, 'xp_required' => $xp, 'title' => ['ml' => 'മിടുക്കൻ'],
        ]);

        $save(100)->assertSessionHasErrors('xp_required');   // level 2 costs 100
        $save(600)->assertSessionHasErrors('xp_required');   // level 4 costs 600
        $save(350)->assertSessionHasNoErrors();

        expect(xpRung(3)->xp_required)->toBe(350);
    });

    it('saves the endless step from Settings', function () {
        $admin = User::factory()->admin()->create();
        $save = fn (mixed $step) => $this->actingAs($admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => 1, 'level_endless_step' => $step,
        ]);

        $this->actingAs($admin)->get(route('admin.settings.index'))->assertOk()->assertSee('level_endless_step');
        $save(500)->assertSessionHasNoErrors();
        $save(0)->assertSessionHasErrors('level_endless_step');

        expect(AppSettings::levelEndlessStep())->toBe(500);
    });
});

describe('earning XP', function () {
    it('pays XP for right and wrong answers, apart from points', function () {
        xpBank(2);

        xpAnswer($this->student)->assertJsonPath('data.xp_awarded', 10);
        xpAnswer($this->student, correct: false)
            ->assertJsonPath('data.xp_awarded', 2)
            ->assertJsonPath('data.points_awarded', 0);

        expect($this->student->refresh()->xp_total)->toBe(12);
    });

    it('pays less for wrong-then-right than for right first time', function () {
        $xp = app(XpCalculator::class);
        $earned = 0;

        foreach (range(1, 6) as $attempt) {
            if ($attempt > 1) {
                expect($earned + $xp->xp(true, $attempt))->toBeLessThan($xp->xp(true, 1));
            }

            $earned += $xp->xp(false, $attempt);
        }
    });

    it('pays less XP for revision', function () {
        xpBank(1);
        xpAnswer($this->student);

        xpAnswer($this->student)
            ->assertJsonPath('data.is_revision', true)
            ->assertJsonPath('data.xp_awarded', 6);
    });

    it('pays XP in the Fix-it Box', function () {
        xpBank(1, level: 1);
        $this->student->forceFill(['xp_total' => 100, 'level' => 2])->save();

        xpAnswer($this->student, '?fix_it=1')->assertJsonPath('data.xp_awarded', 10);
    });
});

describe('new questions', function () {
    it('counts them on the map, on reached levels only, and clears them once answered', function () {
        $this->student->forceFill(['xp_total' => 300, 'level' => 3])->save();
        xpBank(2, level: 1, new: true);
        xpBank(1, new: true);
        xpBank(4, level: 5, new: true);   // still locked
        xpBank(3, level: 1);              // old

        $map = fn (): array => actingAsStudent($this->student)->getJson('/api/v1/me/journey')->assertOk()->json('data');
        $at = fn (array $journey, int $n): int => collect($journey['levels'])->firstWhere('number', $n)['new_questions'];

        $journey = $map();
        expect($journey['new_questions'])->toBe(3)
            ->and($at($journey, 1))->toBe(2)
            ->and($at($journey, 5))->toBe(0);

        foreach (range(1, 3) as $ignored) {
            xpAnswer($this->student, '?new=1');
        }

        expect($map()['new_questions'])->toBe(0);
        actingAsStudent($this->student)->getJson('/api/v1/feed/next?new=1')
            ->assertNotFound()->assertJsonPath('error_code', 'NO_QUESTIONS_AVAILABLE');
    });

    it('serves the new ones first when a level is replayed', function () {
        $this->student->forceFill(['xp_total' => 100, 'level' => 2])->save();
        xpBank(8, level: 1);
        $new = xpBank(1, level: 1, new: true)->first();

        actingAsStudent($this->student)->getJson('/api/v1/feed/next?level=1')
            ->assertOk()
            ->assertJsonPath('data.0.id', $new->id)
            ->assertJsonPath('data.0.is_new', true);
    });

    it('pays double XP, right first time only, and no extra points', function () {
        config(['quiz.scoring.points' => ['easy' => 5, 'medium' => 5, 'hard' => 5], 'quiz.scoring.speed_bonus.enabled' => false]);
        xpBank(1, new: true);

        xpAnswer($this->student)
            ->assertJsonPath('data.xp_awarded', 20)
            ->assertJsonPath('data.points_awarded', 5);

        $missed = xpBank(1, new: true)->first();
        xpAnswer($this->student, '?new=1', correct: false)->assertJsonPath('data.xp_awarded', 2);

        $again = actingAsStudent($this->student)->getJson('/api/v1/feed/next?fix_it=1')->assertOk();
        expect($again->json('data.0.id'))->toBe($missed->id)
            ->and($again->json('data.0.is_new'))->toBeFalse();
    });

    it('calls nothing new that was there before the student joined, or is old', function () {
        $question = xpBank(1, new: true)->first()->refresh();

        expect($question->isNewTo($this->student))->toBeTrue();

        $this->student->forceFill(['created_at' => now()->addMinute()]);
        expect($question->isNewTo($this->student))->toBeFalse();

        $this->student->forceFill(['created_at' => now()->subYear()]);
        $this->travel(15)->days();
        expect($question->isNewTo($this->student))->toBeFalse();
    });

    it('stamps going live once, when both published and verified', function () {
        $question = Question::factory()->inGrade(4)->subject('MATHS')->unverified()->create();
        expect($question->first_live_at)->toBeNull();

        $question->forceFill(['verified_at' => now()])->save();
        $stamped = $question->refresh()->first_live_at;
        expect($stamped)->not->toBeNull();

        $this->travel(3)->days();
        $question->forceFill(['verified_at' => null, 'status' => ContentStatus::Draft])->save();
        $question->forceFill(['verified_at' => now(), 'status' => ContentStatus::Active])->save();

        expect($question->refresh()->first_live_at->equalTo($stamped))->toBeTrue();
    });
});
