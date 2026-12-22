<?php

declare(strict_types=1);

use App\Enums\Feature;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Support\CurrentSubscription;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions()->create();
});

/** A student whose family's subscription ran out yesterday. */
function lapsedStudent(): Student
{
    $student = makeStudent(4);

    subscriptionOf($student->account)->forceFill([
        'status' => SubscriptionStatus::Expired,
        'ends_at' => now()->subDay(),
    ])->save();

    return $student;
}

/** @return list<string> */
function featureCodes(array $features): array
{
    return array_map(fn (Feature $f): string => $f->value, $features);
}

describe('what the account is told', function () {
    it('lists every feature while the trial runs', function () {
        $student = makeStudent(4);

        $features = actingAsStudent($student)->getJson('/api/v1/auth/me')->json('data.features');

        expect($features)->toEqualCanonicalizing(featureCodes(Feature::cases()));
    });

    it('lists only the free features once the subscription lapses', function () {
        $student = lapsedStudent();

        $features = actingAsStudent($student)->getJson('/api/v1/auth/me')->json('data.features');

        expect($features)->toEqualCanonicalizing(featureCodes(Feature::freeDefaults()));
    });

    it('sends each plan with its features, the free one marked', function () {
        $plans = collect($this->getJson('/api/v1/plans')->json('data'));

        $free = $plans->firstWhere('code', 'FREE');

        expect($free['is_free'])->toBeTrue()
            ->and($free['features'])->toEqualCanonicalizing(featureCodes(Feature::freeDefaults()))
            ->and($plans->firstWhere('code', 'FAMILY')['is_free'])->toBeFalse();
    });
});

describe('the feed', function () {
    it('locks each way to play for a lapsed account, and says which', function (array $query, Feature $feature) {
        $student = lapsedStudent();

        if (isset($query['subject_id'])) {
            $query['subject_id'] = Subject::query()->where('code', 'MATHS')->value('id');
        }

        $response = actingAsStudent($student)->getJson('/api/v1/feed/next?'.http_build_query($query));

        expect($response)->toBeErrorEnvelope('FEATURE_LOCKED')
            ->and($response->status())->toBe(402)
            ->and($response->json('feature'))->toBe($feature->value);
    })->with([
        'random' => [[], Feature::RandomQuiz],
        'timed' => [['mode' => 'timed'], Feature::TimedQuiz],
        'photo' => [['type' => 'image_identify'], Feature::PhotoQuiz],
        'by type' => [['type' => 'mcq'], Feature::TypeQuiz],
        'by subject' => [['subject_id' => 1], Feature::SubjectPractice],
    ]);

    it('serves every way to play during the trial', function (array $query) {
        $student = makeStudent(4);

        expect(actingAsStudent($student)->getJson('/api/v1/feed/next?'.http_build_query($query))->status())
            ->not->toBe(402);
    })->with([[[]], [['mode' => 'timed']], [['type' => 'mcq']], [['type' => 'image_identify']]]);

    it('needs every feature a request combines', function () {
        $student = lapsedStudent();
        freeTierIncludes(Feature::TypeQuiz);

        $subjectId = Subject::query()->where('code', 'MATHS')->value('id');

        // Type quiz is free now, but adding a subject must not reach subject
        // practice through the side door.
        $response = actingAsStudent($student)->getJson("/api/v1/feed/next?type=mcq&subject_id={$subjectId}");

        expect($response->json('feature'))->toBe(Feature::SubjectPractice->value);
    });

    it('opens the moment an admin adds the feature to the free plan', function () {
        $student = lapsedStudent();

        freeTierIncludes(Feature::RandomQuiz);
        // The feature alone is not enough by default: a lapsed family's answer
        // allowance (0) is the second gate - see SubscriptionTest.
        config()->set('quiz.subscription.lapsed_daily_limit', 5);

        actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();
    });

    it('rejects an unknown mode rather than guessing', function () {
        actingAsStudent(makeStudent(4))->getJson('/api/v1/feed/next?mode=blitz')->assertStatus(422);
    });
});

describe('fixed routes', function () {
    it('keeps the free features open to a lapsed account', function (string $url) {
        $student = lapsedStudent();

        expect(actingAsStudent($student)->getJson($url)->status())->not->toBe(402);
    })->with([
        '/api/v1/daily-quiz',
        '/api/v1/me/progress',
        '/api/v1/me/journey',
        '/api/v1/me/badges',
        '/api/v1/leaderboards',
        '/api/v1/me/rank',
        '/api/v1/rewards',
    ]);

    it('locks the paid ones', function (string $url, Feature $feature) {
        $student = lapsedStudent();

        $response = actingAsStudent($student)->getJson($url);

        expect($response)->toBeErrorEnvelope('FEATURE_LOCKED')
            ->and($response->json('feature'))->toBe($feature->value);
    })->with([
        ['/api/v1/me/review', Feature::Review],
        ['/api/v1/toppers', Feature::Toppers],
    ]);

    it('locks a free feature an admin takes off the free plan', function () {
        $student = lapsedStudent();

        Plan::free()->forceFill(['features' => []])->save();

        expect(actingAsStudent($student)->getJson('/api/v1/me/journey'))
            ->toBeErrorEnvelope('FEATURE_LOCKED');
    });

    it('keeps the daily quiz open to everyone, whatever a plan ticks', function (bool $lapsed) {
        $student = $lapsed ? lapsedStudent() : makeStudent(4);

        Plan::query()->update(['features' => []]);

        actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk();

        expect(actingAsStudent($student)->getJson('/api/v1/auth/me')->json('data.features'))
            ->toContain(Feature::DailyQuiz->value);
    })->with(['no plan' => true, 'on a plan' => false]);
});

describe('question groups', function () {
    it('tells the app which feature opens each group', function () {
        $student = lapsedStudent();

        $group = QuestionGroup::factory()->readAndAnswer()->create();
        $group->questions()->sync(Question::query()->limit(2)->pluck('id'));

        $listed = actingAsStudent($student)->getJson('/api/v1/question-groups')->json('data.0');

        expect($listed['feature'])->toBe(Feature::ReadAndAnswer->value);
    });

    it('refuses to open a locked group', function () {
        $student = lapsedStudent();

        $group = QuestionGroup::factory()->create();
        $group->questions()->sync(Question::query()->limit(2)->pluck('id'));

        $response = actingAsStudent($student)->getJson("/api/v1/question-groups/{$group->id}");

        expect($response)->toBeErrorEnvelope('FEATURE_LOCKED')
            ->and($response->json('feature'))->toBe(Feature::GroupQuiz->value);
    });
});

describe('where the free list comes from', function () {
    it('gives a paid plan the free features even when they are unticked', function () {
        $student = makeStudent(4);
        $plan = subscriptionOf($student->account)->plan;
        $plan->forceFill(['features' => [Feature::RandomQuiz->value]])->save();

        $features = actingAsStudent($student)->getJson('/api/v1/auth/me')->json('data.features');

        expect($features)->toContain(Feature::RandomQuiz->value)
            ->toContain(Feature::DailyQuiz->value)
            ->not->toContain(Feature::TimedQuiz->value);
    });

    it('never locks a paying family out when features were never configured', function () {
        // A server that has the code but not the migration: every plan's
        // features read as null. Paying for a plan must still open it.
        Plan::query()->update(['features' => null]);

        $student = makeStudent(4);

        expect(actingAsStudent($student)->getJson('/api/v1/auth/me')->json('data.features'))
            ->toEqualCanonicalizing(featureCodes(Feature::cases()));

        actingAsStudent($student)->getJson('/api/v1/feed/next?mode=timed')->assertOk();

        // And the free tier stays at its defaults, not everything.
        expect(CurrentSubscription::featuresFor(lapsedStudent()))
            ->toEqualCanonicalizing(Feature::freeDefaults());
    });

    it('survives a server where the features column does not exist yet', function () {
        // Code deployed, migration not run: the row arrives with no `features`
        // attribute at all, and strict mode throws on reading one.
        $family = Plan::query()->select(['id', 'code', 'includes_premium'])->where('code', 'FAMILY')->firstOrFail();

        expect($family->allows(Feature::TimedQuiz))->toBeTrue()
            ->and($family->featureList())->toHaveCount(count(Feature::cases()));
    });

    it('honours a plan an admin deliberately left with no features', function () {
        $student = makeStudent(4);
        subscriptionOf($student->account)->plan->forceFill(['features' => []])->save();

        expect(actingAsStudent($student)->getJson('/api/v1/feed/next'))->toBeErrorEnvelope('FEATURE_LOCKED');
    });

    it('falls back to the built-in list when the FREE row is gone', function () {
        Plan::free()->delete();

        expect(CurrentSubscription::featuresFor(lapsedStudent()))
            ->toBe(Feature::freeDefaults());
    });

    it('treats a student with no subscription at all, or no student, as free, never as paid', function () {
        $student = Student::factory()->forAccount(User::factory()->create())->inGrade(4)->create();

        expect(CurrentSubscription::featuresFor($student))
            ->toEqualCanonicalizing(Feature::freeDefaults())
            ->and(CurrentSubscription::featuresFor(null))
            ->toEqualCanonicalizing(Feature::freeDefaults());
    });
});

describe('the daily quiz on the free tier', function () {
    it('can be finished however small the lapsed allowance is', function () {
        config()->set('quiz.daily_quiz.size', 3);
        config()->set('quiz.subscription.lapsed_daily_limit', 1);

        $student = lapsedStudent();

        $questions = Question::query()
            ->whereIn('id', collect(actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.questions'))->pluck('id'))
            ->with('options')
            ->get();

        expect($questions)->toHaveCount(3);

        foreach ($questions as $question) {
            actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
                'question_id' => $question->id,
                'answer' => ['option_id' => $question->options->first()->id],
            ])->assertOk();
        }
    });

    it('does not spend the allowance the rest of the app uses', function () {
        config()->set('quiz.daily_quiz.size', 2);
        config()->set('quiz.subscription.lapsed_daily_limit', 1);

        $student = lapsedStudent();
        freeTierIncludes(Feature::RandomQuiz);

        foreach (actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.questions') as $q) {
            $question = Question::query()->with('options')->findOrFail($q['id']);

            actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
                'question_id' => $question->id,
                'answer' => ['option_id' => $question->options->first()->id],
            ])->assertOk();
        }

        // Two daily answers in, the one feed answer is still there to use.
        $next = actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk()->json('data.0');

        actingAsStudent($student)->postJson('/api/v1/answers', [
            'question_id' => $next['id'],
            'answer' => ['option_ids' => [$next['options'][0]['id']]],
        ])->assertOk();
    });
});
