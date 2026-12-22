<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\Level;
use App\Models\Question;
use App\Models\Reward;
use App\Models\RewardClaim;
use App\Models\Student;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->student = makeStudent(4);
});

/** Every right answer worth exactly this many points and this much XP. */
function pointsPerCorrect(int $points): void
{
    config()->set('quiz.scoring.points', ['easy' => $points, 'medium' => $points, 'hard' => $points]);
    config()->set('quiz.scoring.speed_bonus.enabled', false);
    config()->set('quiz.xp', ['correct' => $points, 'wrong' => 2, 'new_question_multiplier' => 1]);
}

/** Answer one question from the feed, correctly or not. */
function answerNext(Student $user, bool $correct = true): ?TestResponse
{
    $served = actingAsStudent($user)->getJson('/api/v1/feed/next');

    if ($served->status() !== 200) {
        return null;
    }

    $question = Question::query()->with('options')->findOrFail($served->json('data.0.id'));

    return actingAsStudent($user)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', $correct)->id],
    ]);
}

describe('levels', function () {
    it('derives the level from XP rather than counting up', function () {
        pointsPerCorrect(10);

        Question::factory()->count(12)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        for ($i = 0; $i < 11; $i++) {
            answerNext($this->student);
        }

        // 110 XP crosses level 2's 100 XP threshold.
        expect($this->student->fresh())
            ->xp_total->toBe(110)
            ->level->toBe(2);
    });

    it('announces a level up on the answer that causes it', function () {
        pointsPerCorrect(60);

        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        $first = answerNext($this->student);
        expect($first->json('data.level_up'))->toBeFalse();

        // 120 XP - past the 100 needed for level 2.
        $second = answerNext($this->student);
        expect($second->json('data.level_up'))->toBeTrue();
    });

    it('recalculates everyone when the curve is re-costed', function () {
        pointsPerCorrect(10);
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        expect($this->student->fresh()->level)->toBe(1);

        // Make level 2 cheap; the next answer picks it up with no migration.
        Level::query()->where('level_number', 2)->update(['xp_required' => 5]);

        answerNext($this->student);

        expect($this->student->fresh()->level)->toBe(2);
    });

    it('reports how much XP the next level needs', function () {
        pointsPerCorrect(10);
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);

        $response = actingAsStudent($this->student)->getJson('/api/v1/me/progress');

        expect($response->json('data.level.number'))->toBe(1)
            ->and($response->json('data.level.xp_for_next'))->toBe(100)
            ->and($response->json('data.level.xp_to_next'))->toBe(90)
            ->and($response->json('data.level.is_max'))->toBeFalse();
    });
});

describe('the journey map', function () {
    it('returns the whole ladder with a state on every rung', function () {
        $response = actingAsStudent($this->student)->getJson('/api/v1/me/journey');

        $response->assertOk();

        $levels = collect($response->json('data.levels'));

        // The seeded curve is ten levels; the endpoint reads rows, so it must
        // report however many there are rather than a hard-coded ten.
        expect($levels)->toHaveCount(Level::query()->count())
            ->and($levels->pluck('number')->all())->toBe(range(1, $levels->count()))
            ->and($levels->pluck('state')->unique()->diff(['done', 'current', 'locked']))->toBeEmpty();

        // A brand-new student sits on level 1: nothing done, the rest locked.
        expect($levels->firstWhere('number', 1)['state'])->toBe('current')
            ->and($levels->firstWhere('number', 2)['state'])->toBe('locked')
            ->and($levels->where('state', 'done'))->toBeEmpty();
    });

    it('moves the current marker up as XP is earned', function () {
        pointsPerCorrect(60);
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        answerNext($this->student);

        $levels = collect(actingAsStudent($this->student)->getJson('/api/v1/me/journey')->json('data.levels'));

        // 120 XP is past level 2's 100, short of level 3's 300.
        expect($levels->firstWhere('number', 1)['state'])->toBe('done')
            ->and($levels->firstWhere('number', 2)['state'])->toBe('current')
            ->and($levels->firstWhere('number', 3)['state'])->toBe('locked')
            // What is still to earn for a locked rung, not its total cost.
            ->and($levels->firstWhere('number', 3)['xp_to_unlock'])->toBe(180)
            ->and($levels->firstWhere('number', 2)['xp_to_unlock'])->toBe(0);
    });

    it('agrees with me/progress about where the student stands', function () {
        pointsPerCorrect(60);
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        answerNext($this->student);

        $journey = actingAsStudent($this->student)->getJson('/api/v1/me/journey')->json('data.level');
        $progress = actingAsStudent($this->student)->getJson('/api/v1/me/progress')->json('data.level');

        expect($journey)->toBe($progress);
    });
});

describe('streaks', function () {
    it('counts one day however many questions are answered', function () {
        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        answerNext($this->student);
        answerNext($this->student);

        expect($this->student->fresh()->streak_current)->toBe(1);
    });

    it('extends across consecutive days and resets after a gap', function () {
        Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        expect($this->student->fresh()->streak_current)->toBe(1);

        $this->travel(1)->day();
        answerNext($this->student);
        expect($this->student->fresh()->streak_current)->toBe(2);

        $this->travel(1)->day();
        answerNext($this->student);
        expect($this->student->fresh())->streak_current->toBe(3)->streak_best->toBe(3);

        // Miss a day and the run starts over, but the best is remembered.
        $this->travel(3)->days();
        answerNext($this->student);
        expect($this->student->fresh())->streak_current->toBe(1)->streak_best->toBe(3);
    });
});

describe('badges', function () {
    it('awards a badge as soon as its target is met', function () {
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        $response = answerNext($this->student);

        // FIRST_STEPS needs a single answer.
        expect(collect($response->json('data.badges_earned'))->pluck('code'))
            ->toContain('FIRST_STEPS');

        expect($this->student->badges()->where('code', 'FIRST_STEPS')->first()->pivot->earned_at)
            ->not->toBeNull();
    });

    it('announces a badge only once', function () {
        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        $second = answerNext($this->student);

        expect(collect($second->json('data.badges_earned'))->pluck('code'))
            ->not->toContain('FIRST_STEPS');

        expect(RewardClaim::query()->count())->toBe(0);   // unrelated, but nothing leaked
        expect($this->student->badges()->wherePivot('badge_id', Badge::query()->where('code', 'FIRST_STEPS')->value('id'))->count())
            ->toBe(1);
    });

    it('tracks progress towards a badge not yet earned', function () {
        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        answerNext($this->student);

        $response = actingAsStudent($this->student)->getJson('/api/v1/me/badges');

        $tenCorrect = collect($response->json('data'))->firstWhere('code', 'TEN_CORRECT');

        expect($tenCorrect['progress'])->toBe(2)
            ->and($tenCorrect['target'])->toBe(10)
            ->and($tenCorrect['percent'])->toBe(20)
            ->and($tenCorrect['earned'])->toBeFalse();
    });

    it('adds a new badge from data alone', function () {
        Badge::query()->create([
            'code' => 'TRY_HARD',
            'name' => ['en' => 'Try Hard', 'ml' => 'ശ്രമശാലി'],
            'criteria' => ['type' => 'total_answered', 'value' => 2],
            'is_active' => true,
        ]);

        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        $second = answerNext($this->student);

        expect(collect($second->json('data.badges_earned'))->pluck('code'))->toContain('TRY_HARD');
    });
});

describe('daily rewards', function () {
    it('offers the reward for the current day of the run', function () {
        $response = actingAsStudent($this->student)->getJson('/api/v1/rewards');

        $response->assertOk();

        expect($response->json('data.streak_day'))->toBe(1)
            ->and($response->json('data.available'))->toBeTrue()
            ->and($response->json('data.today.day_index'))->toBe(1)
            ->and($response->json('data.cycle'))->toHaveCount(7);
    });

    it('grants coins only, and records the claim', function () {
        $response = actingAsStudent($this->student)->postJson('/api/v1/rewards/daily/claim');

        $response->assertOk();

        expect($response->json('data.granted.coins'))->toBe(5)
            ->and($response->json('data.granted'))->not->toHaveKey('xp')
            ->and($response->json('data.level_up'))->toBeFalse();

        // Points come from answers alone: turning up cannot climb a board or a level.
        expect($this->student->fresh())->coins->toBe(5)->points_total->toBe(0)->level->toBe(1);

        expect(RewardClaim::query()->where('student_id', $this->student->id)->count())->toBe(1);
    });

    it('cannot be claimed twice in a day', function () {
        actingAsStudent($this->student)->postJson('/api/v1/rewards/daily/claim')->assertOk();

        $again = actingAsStudent($this->student)->postJson('/api/v1/rewards/daily/claim');

        expect($again)->toBeErrorEnvelope('REWARD_ALREADY_CLAIMED');

        // A double tap must not double-award.
        expect($this->student->fresh()->coins)->toBe(5);
    });

    it('moves up the cycle as the streak grows', function () {
        Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);
        $this->travel(1)->day();
        answerNext($this->student);

        $response = actingAsStudent($this->student)->getJson('/api/v1/rewards');

        expect($response->json('data.streak_day'))->toBe(2)
            ->and($response->json('data.today.day_index'))->toBe(2)
            ->and($response->json('data.today.coins'))->toBe(5)
            ->and($response->json('data.today'))->not->toHaveKey('xp');
    });

    it('wraps back to day one after the cycle completes', function () {
        expect(Reward::forStreakDay(8)->day_index)->toBe(1);
        expect(Reward::forStreakDay(15)->day_index)->toBe(1);
    });
});

describe('progress and stats', function () {
    it('reports per-subject mastery alongside the totals', function () {
        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student, correct: true);
        answerNext($this->student, correct: false);

        $response = actingAsStudent($this->student)->getJson('/api/v1/me/progress');

        $response->assertOk();

        expect($response->json('data.totals.answered'))->toBe(2)
            ->and($response->json('data.totals.correct'))->toBe(1)
            ->and((float) $response->json('data.totals.accuracy'))->toBe(50.0)
            ->and($response->json('data.subjects.0.subject.code'))->toBe('MATHS')
            ->and((float) $response->json('data.subjects.0.accuracy'))->toBe(50.0)
            // One subject so far, so its points are all of the student's.
            ->and($response->json('data.subjects.0.points'))->toBeGreaterThan(0)
            ->toBe($this->student->fresh()->points_total);
    });

    it('reports activity for a period', function () {
        Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

        answerNext($this->student);

        $response = actingAsStudent($this->student)->getJson('/api/v1/me/stats?period=daily');

        expect($response->json('data.period'))->toBe('daily')
            ->and($response->json('data.answered'))->toBe(1)
            ->and($response->json('data.correct'))->toBe(1)
            ->and((float) $response->json('data.accuracy'))->toBe(100.0);
    });

    it('rejects an unknown period', function () {
        $response = actingAsStudent($this->student)->getJson('/api/v1/me/stats?period=fortnightly');

        expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
    });
});
