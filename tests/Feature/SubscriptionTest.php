<?php

declare(strict_types=1);

use App\Actions\GrantSubscription;
use App\Actions\StartTrial;
use App\Enums\Feature;
use App\Enums\SubscriptionStatus;
use App\Models\Grade;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subscription;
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
});

/** Registers through the real endpoint, so the trial is created the way it is in life. */
function registerAccount(array $overrides = []): array
{
    $grade = Grade::query()->where('number', 4)->firstOrFail();

    $response = test()->postJson('/api/v1/auth/register', [
        'name' => 'Reshma',
        'student_name' => 'Ammu',
        'phone' => '9847000401',
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $grade->id,
        ...registrationFields(),
        ...$overrides,
    ]);

    $response->assertCreated();

    return [$response, User::query()->where('phone', $overrides['phone'] ?? '9847000401')->firstOrFail()];
}

describe('the trial', function () {
    it('starts one for every new account', function () {
        [, $account] = registerAccount();

        $subscription = subscriptionOf($account);

        expect($subscription)->not->toBeNull()
            ->and($subscription->status)->toBe(SubscriptionStatus::Trialing)
            ->and($subscription->isEntitled())->toBeTrue()
            ->and($subscription->plan->code)->toBe('TRIAL');
    });

    it('runs for the configured number of days', function () {
        [, $account] = registerAccount();

        expect(subscriptionOf($account)->daysRemaining())
            ->toBe((int) config('quiz.subscription.trial_days'));
    });

    it('belongs to the student, in their exam category', function () {
        [, $account] = registerAccount();
        $student = $account->defaultStudent();

        expect(subscriptionOf($account)->student_id)->toBe($student->id)
            ->and(subscriptionOf($account)->exam_category_id)->toBe($student->exam_category_id)
            ->and($student->exam_category_id)->not->toBeNull();
    });

    it('does not renew - there is nothing to charge', function () {
        [, $account] = registerAccount();

        expect(subscriptionOf($account)->auto_renew)->toBeFalse()
            ->and(subscriptionOf($account)->plan_price_id)->toBeNull();
    });

    it('is not started twice', function () {
        [, $account] = registerAccount();

        app(StartTrial::class)($account);

        // Registration is retried more often than anyone expects.
        expect(Subscription::query()->where('user_id', $account->id)->count())->toBe(1);
    });
});

describe('student slots', function () {
    it('lets an account add a second child, who starts a trial of their own', function () {
        [, $account] = registerAccount();

        $id = actingAsAccount($account)->postJson('/api/v1/students', [
            'name' => 'Ananya',
            'grade_id' => Grade::query()->where('number', 6)->value('id'),
        ])->assertCreated()->json('data.id');

        $sibling = Student::query()->findOrFail($id);

        expect($account->students()->count())->toBe(2)
            ->and(subscriptionOf($sibling)?->status)->toBe(SubscriptionStatus::Trialing)
            ->and(subscriptionOf($sibling)->exam_category_id)->toBe($sibling->exam_category_id);
    });

    it('refuses a child past the account cap, and says so', function () {
        config(['quiz.subscription.max_students' => 2]);

        [, $account] = registerAccount();
        Student::factory()->forAccount($account)->inGrade(6)->create();

        $response = actingAsAccount($account)->postJson('/api/v1/students', [
            'name' => 'Third',
            'grade_id' => Grade::query()->where('number', 5)->value('id'),
        ]);

        expect($response)->toBeErrorEnvelope('STUDENT_LIMIT_REACHED');

        expect($response->json('students_used'))->toBe(2)
            ->and($response->json('student_slots'))->toBe(2)
            ->and($account->students()->count())->toBe(2);
    });

    it('tells the app how many student slots are free, so it can hide Add student', function () {
        [, $account] = registerAccount();

        $me = actingAsAccount($account)->getJson('/api/v1/auth/me');
        $cap = (int) config('quiz.subscription.max_students');

        expect($me->json('data.student_slots'))->toBe($cap)
            ->and($me->json('data.student_slots_free'))->toBe($cap - 1);
    });

    it('never blocks the first child at registration', function () {
        // An account is created, put on a plan and given a child in one
        // transaction. If the slot check ran on the first student, signing up
        // would fail for everybody.
        Plan::query()->where('is_default', true)->update(['included_students' => 0]);

        [, $account] = registerAccount(['phone' => '9847000402']);

        expect($account->students()->count())->toBe(1);
    });
});

describe('a lapsed account', function () {
    beforeEach(function () {
        [, $this->account] = registerAccount();
        $this->student = $this->account->students()->firstOrFail();

        // The daily cap only bites where the free tier can reach the feed, and
        // by default it cannot - so these tests open the random feed to it.
        // The lock itself is covered in FeatureGateTest.
        freeTierIncludes(Feature::RandomQuiz);

        Question::factory()->count(30)->inGrade(4)->subject('MATHS')->withOptions()->create();
    });

    /** Answers questions until the API stops accepting them, or the cap is hit. */
    function answerUpTo(Student $student, int $tries): array
    {
        $codes = [];

        for ($i = 0; $i < $tries; $i++) {
            $next = actingAsStudent($student)->getJson('/api/v1/feed/next');

            if ($next->status() !== 200) {
                $codes[] = $next->json('error_code');

                continue;
            }

            $question = $next->json('data.0');

            $answer = actingAsStudent($student)->postJson('/api/v1/answers', [
                'question_id' => $question['id'],
                'answer' => ['option_ids' => [$question['options'][0]['id']]],
            ]);

            $codes[] = $answer->status() === 200 ? 'ok' : $answer->json('error_code');
        }

        return $codes;
    }

    it('answers freely while the trial is running', function () {
        expect(answerUpTo($this->student, 8))->each->toBe('ok');
    });

    it('is capped at lapsed_daily_limit when an admin raises it above 0', function () {
        config()->set('quiz.subscription.lapsed_daily_limit', 3);

        subscriptionOf($this->account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        $codes = answerUpTo($this->student, 6);

        expect(array_slice($codes, 0, 3))->each->toBe('ok');
        expect($codes[3])->toBe('SUBSCRIPTION_REQUIRED');
    });

    it('is told before the next question is shown, not after answering it', function () {
        config()->set('quiz.subscription.lapsed_daily_limit', 2);

        subscriptionOf($this->account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        answerUpTo($this->student, 2);

        // The apps turn this into a "see plans" popup - better than showing a
        // question the child then cannot answer.
        expect(actingAsStudent($this->student)->getJson('/api/v1/feed/next'))
            ->toBeErrorEnvelope('SUBSCRIPTION_REQUIRED');
    });

    it('gets no feed questions at all by default - only the daily quiz', function () {
        subscriptionOf($this->account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        expect((int) config('quiz.subscription.lapsed_daily_limit'))->toBe(0)
            ->and(actingAsStudent($this->student)->getJson('/api/v1/feed/next'))
            ->toBeErrorEnvelope('SUBSCRIPTION_REQUIRED');
    });

    it('lapses one child without touching a sibling on their own plan', function () {
        config()->set('quiz.subscription.lapsed_daily_limit', 2);

        $sibling = Student::factory()->forAccount($this->account)->inGrade(4)->create();
        app(StartTrial::class)->forStudent($sibling);

        subscriptionOf($this->student)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        // The lapsed child has their own allowance, spent by their own answers.
        $codes = answerUpTo($this->student, 3);

        expect(array_slice($codes, 0, 2))->each->toBe('ok')
            ->and($codes[2])->toBe('SUBSCRIPTION_REQUIRED')
            // The sibling's trial is theirs, and still running.
            ->and(answerUpTo($sibling, 4))->each->toBe('ok');
    });

    it('keeps everything it earned', function () {
        answerUpTo($this->student, 3);
        $points = $this->student->fresh()->points_total;

        subscriptionOf($this->account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        // Nothing is ever taken away - only what they can still do changes.
        expect($this->student->fresh()->points_total)->toBe($points)
            ->and(actingAsStudent($this->student)->getJson('/api/v1/me/progress')->status())->toBe(200);
    });
});

describe('premium questions', function () {
    it('are hidden from an account whose plan does not include them', function () {
        [, $account] = registerAccount();
        $student = $account->students()->firstOrFail();

        subscriptionOf($account)->plan->forceFill(['includes_premium' => false])->save();

        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['is_premium' => true]);

        // Absent from the pool, rather than served and then refused.
        expect(actingAsStudent($student)->getJson('/api/v1/feed/next'))
            ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
    });

    it('are served while the plan includes them', function () {
        [, $account] = registerAccount();
        $student = $account->students()->firstOrFail();

        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['is_premium' => true]);

        actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();
    });

    it('are hidden once the subscription lapses, whatever the plan says', function () {
        // Let the lapsed account reach the feed at all, so this tests premium.
        config()->set('quiz.subscription.lapsed_daily_limit', 5);

        [, $account] = registerAccount();
        $student = $account->students()->firstOrFail();
        freeTierIncludes(Feature::RandomQuiz);

        subscriptionOf($account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions()
            ->create(['is_premium' => true]);

        expect(actingAsStudent($student)->getJson('/api/v1/feed/next'))
            ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
    });
});

describe('the endpoints', function () {
    it('lists plans without a token', function () {
        $response = $this->getJson('/api/v1/plans');

        expect($response)->toBeSuccessEnvelope();

        $family = collect($response->json('data'))->firstWhere('code', 'FAMILY');

        expect($family['prices'])->toHaveCount(3)
            ->and(collect($family['prices'])->pluck('period')->all())
            ->toEqualCanonicalizing(['monthly', 'half_yearly', 'yearly']);
    });

    it('carries a base price to strike through, and the percent off', function () {
        $family = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'FAMILY');
        $yearly = collect($family['prices'])->firstWhere('period', 'yearly');

        expect($yearly['has_discount'])->toBeTrue()
            ->and($yearly['base_amount'])->toBe(238800)
            ->and($yearly['base_amount_display'])->toBe('₹2,388')
            // Computed on the server so two surfaces cannot round it differently.
            ->and($yearly['discount_percent'])->toBe(28)
            ->and($yearly['savings_display'])->toBe('₹689');
    });

    it('reports no discount when there is no base price', function () {
        $family = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'FAMILY');
        $monthly = collect($family['prices'])->firstWhere('period', 'monthly');

        expect($monthly['base_amount'])->toBeNull()
            ->and($monthly['has_discount'])->toBeFalse()
            ->and($monthly['discount_percent'])->toBe(0)
            ->and($monthly['savings_display'])->toBeNull();
    });

    it('refuses to call a base price a discount when it is not higher', function () {
        $price = PlanPrice::query()->firstOrFail();

        // A base at or below the charged amount is a lie told in the shop window.
        $price->forceFill(['amount' => 19900, 'base_amount' => 19900])->save();
        expect($price->hasDiscount())->toBeFalse();

        $price->forceFill(['base_amount' => 9900])->save();
        expect($price->hasDiscount())->toBeFalse()
            ->and($price->discountPercent())->toBe(0);
    });

    it('formats money the Indian way', function () {
        $family = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'FAMILY');
        $yearly = collect($family['prices'])->firstWhere('period', 'yearly');

        // 169900 paise is 1,69,900 - not 169,900.
        expect($yearly['amount'])->toBe(169900)
            ->and($yearly['amount_display'])->toBe('₹1,699');
    });

    it('reports the account standing with slots used and free', function () {
        [, $account] = registerAccount();

        $response = actingAsAccount($account)->getJson('/api/v1/subscription');

        expect($response)->toBeSuccessEnvelope()
            ->and($response->json('data.status'))->toBe('trialing')
            ->and($response->json('data.is_entitled'))->toBeTrue()
            ->and($response->json('data.student.name'))->toBe('AMMU')
            ->and($response->json('data.exam_category.code'))->toBe('LSS')
            ->and($response->json('data.slots_total'))->toBe((int) config('quiz.subscription.max_students'))
            ->and($response->json('data.slots_used'))->toBe(1)
            ->and($response->json('data.slots_free'))->toBe((int) config('quiz.subscription.max_students') - 1);
    });

    it('reports a lapsed account as not entitled, with its daily limit', function () {
        [, $account] = registerAccount();

        subscriptionOf($account)->forceFill([
            'status' => SubscriptionStatus::Expired,
            'ends_at' => now()->subDay(),
        ])->save();

        $response = actingAsAccount($account->fresh())->getJson('/api/v1/subscription');

        expect($response->json('data.is_entitled'))->toBeFalse()
            ->and($response->json('data.days_remaining'))->toBe(0)
            ->and($response->json('data.daily_answer_limit'))
            ->toBe((int) config('quiz.subscription.lapsed_daily_limit'));
    });
});

describe('accounts that predate subscriptions', function () {
    it('are treated as lapsed, never as unlimited', function () {
        $student = makeStudent(4);
        $account = $student->account;

        Subscription::query()->where('user_id', $account->id)->delete();

        // Absent entitlement is not full entitlement.
        expect(CurrentSubscription::dailyLimitFor($student->fresh()))
            ->toBe((int) config('quiz.subscription.lapsed_daily_limit'))
            ->and(CurrentSubscription::allowsPremium($student->fresh()))->toBeFalse();
    });

    it('are given a trial by the backfill', function () {
        $student = makeStudent(4);
        $account = $student->account;

        Subscription::query()->where('user_id', $account->id)->delete();

        app(StartTrial::class)($account->fresh());

        expect(subscriptionOf($account)->status)->toBe(SubscriptionStatus::Trialing);
    });
});

describe('a granted subscription records what is paid', function () {
    beforeEach(function () {
        [, $this->account] = registerAccount();
        $this->admin = User::factory()->admin()->create();
        $this->family = Plan::query()->where('code', 'FAMILY')->firstOrFail();
        $this->yearly = $this->family->prices()->where('period', 'yearly')->firstOrFail();
    });

    it('stores the price and says so in the history', function () {
        app(GrantSubscription::class)($this->account->defaultStudent(), [
            'plan_id' => $this->family->id,
            'plan_price_id' => $this->yearly->id,
            'status' => 'active',
            'extra_students' => 0,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Paid by UPI',
        ], $this->admin);

        $subscription = subscriptionOf($this->account);

        expect($subscription->plan_price_id)->toBe($this->yearly->id)
            // The history says the amount, so the ledger reads without a join.
            ->and($subscription->events()->first()->summary)->toContain('₹1,699')
            ->and($subscription->events()->first()->summary)->toContain('yearly');
    });

    it('drops a price belonging to a different plan', function () {
        $other = Plan::query()->create([
            'code' => 'OTHER',
            'name' => ['ml' => 'മറ്റ്', 'en' => 'Other'],
            'included_students' => 2,
            'is_active' => true,
        ]);

        app(GrantSubscription::class)($this->account->defaultStudent(), [
            'plan_id' => $other->id,
            // Belongs to FAMILY, not to the plan being granted. Recording it
            // would say this account pays for something it is not on.
            'plan_price_id' => $this->yearly->id,
            'status' => 'active',
            'extra_students' => 0,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Mismatch',
        ], $this->admin);

        expect(subscriptionOf($this->account)->plan_price_id)->toBeNull();
    });

    it('tells the family what they pay', function () {
        app(GrantSubscription::class)($this->account->defaultStudent(), [
            'plan_id' => $this->family->id,
            'plan_price_id' => $this->yearly->id,
            'status' => 'active',
            'extra_students' => 0,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Paid by UPI',
        ], $this->admin);

        $response = actingAsAccount($this->account->fresh())->getJson('/api/v1/subscription');

        expect($response->json('data.price.amount_display'))->toBe('₹1,699')
            ->and($response->json('data.price.period_label'))->toBe('Yearly');
    });

    it('leaves the price null on a trial - nothing was bought', function () {
        $response = actingAsAccount($this->account)->getJson('/api/v1/subscription');

        expect($response->json('data.price'))->toBeNull();
    });
});
