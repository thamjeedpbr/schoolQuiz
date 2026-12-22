<?php

declare(strict_types=1);

use App\Actions\ApplyPayment;
use App\Enums\BillingPeriod;
use App\Enums\Feature;
use App\Enums\SubscriptionStatus;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Question;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Plans are sold per exam category and held per student: an LSS child and a USS
 * child on one account are on two plans at two prices, each with a free trial
 * of their own in their own category. docs/subscriptions.md.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    $this->lss = ExamCategory::query()->where('code', 'LSS')->firstOrFail();
    $this->uss = ExamCategory::query()->where('code', 'USS')->firstOrFail();

    // Ammu in class 4 (LSS), Kiran in class 6 (USS), one account.
    $this->ammu = makeStudent(4, ['name' => 'AMMU', 'is_default' => true]);
    $this->account = $this->ammu->account;
    $this->kiran = Student::factory()->forAccount($this->account)->inGrade(6)->create(['name' => 'KIRAN']);
    app(App\Actions\StartTrial::class)->forStudent($this->kiran);
});

/** A plan sold only to $category, at ₹$rupees a month. */
function categoryPlan(ExamCategory $category, int $rupees): PlanPrice
{
    $plan = Plan::query()->create([
        'code' => $category->code.'_PLAN',
        'exam_category_id' => $category->id,
        'name' => ['ml' => $category->code, 'en' => $category->code.' plan'],
        'included_students' => 1,
        'includes_premium' => true,
        'features' => array_map(fn (Feature $f): string => $f->value, Feature::storable()),
        'is_active' => true,
    ]);

    return $plan->prices()->create([
        'period' => BillingPeriod::Monthly,
        'amount' => $rupees * 100,
        'currency' => 'INR',
        'is_active' => true,
    ]);
}

describe('the free trial', function () {
    it('gives each child their own, in their own category', function () {
        expect(subscriptionOf($this->ammu)->exam_category_id)->toBe($this->lss->id)
            ->and(subscriptionOf($this->kiran)->exam_category_id)->toBe($this->uss->id)
            ->and(subscriptionOf($this->ammu)->id)->not->toBe(subscriptionOf($this->kiran)->id)
            ->and(subscriptionOf($this->kiran)->status)->toBe(SubscriptionStatus::Trialing);
    });

    it('starts again when a class change moves a child into a new category, once', function () {
        // Ammu's LSS trial ran out; she moves up to class 5, which is USS.
        subscriptionOf($this->ammu)->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDay()])->save();

        $this->ammu->fresh()->forceFill(['grade_id' => Grade::query()->where('number', 5)->value('id')])->save();

        $ammu = $this->ammu->fresh();

        expect($ammu->exam_category_id)->toBe($this->uss->id)
            ->and(subscriptionOf($ammu)->status)->toBe(SubscriptionStatus::Trialing)
            ->and(Subscription::query()->where('student_id', $ammu->id)->count())->toBe(2);

        // Back into LSS: the row she had there, lapsed - not a second LSS trial.
        $ammu->forceFill(['grade_id' => Grade::query()->where('number', 4)->value('id')])->save();

        expect(subscriptionOf($ammu)->isEntitled())->toBeFalse()
            ->and(Subscription::query()->where('student_id', $ammu->id)->count())->toBe(2);
    });
});

describe('one child lapsing', function () {
    it('leaves the sibling on their own plan', function () {
        // Kiran's own class: a child is only served their own exam's questions.
        Question::factory()->count(5)->inGrade(6)->inExamCategory('USS')->subject('MATHS')->withOptions()->create(['medium' => null]);

        subscriptionOf($this->ammu)->forceFill(['status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDay()])->save();

        // Lapsed, the feed is not on the free tier.
        expect(actingAsStudent($this->ammu)->getJson('/api/v1/feed/next'))->toBeErrorEnvelope('FEATURE_LOCKED');

        actingAsStudent($this->kiran)->getJson('/api/v1/feed/next')->assertOk();

        // And auth/me reports each child's own features.
        expect(actingAsStudent($this->kiran)->getJson('/api/v1/auth/me')->json('data.features'))
            ->toContain(Feature::RandomQuiz->value)
            ->and(actingAsStudent($this->ammu)->getJson('/api/v1/auth/me')->json('data.features'))
            ->not->toContain(Feature::RandomQuiz->value);
    });
});

describe('the price list', function () {
    it('offers a category its own plans in place of the general ones', function () {
        categoryPlan($this->lss, 149);

        $codes = collect($this->getJson('/api/v1/plans?exam_category_id='.$this->lss->id)->assertOk()->json('data'))
            ->pluck('code')->all();

        expect($codes)->toContain('LSS_PLAN')->toContain('FREE')->not->toContain('FAMILY');
    });

    it('falls back to the general plans for a category with none of its own', function () {
        categoryPlan($this->lss, 149);

        $codes = collect($this->getJson('/api/v1/plans?exam_category_id='.$this->uss->id)->json('data'))
            ->pluck('code')->all();

        expect($codes)->toContain('FAMILY')->not->toContain('LSS_PLAN');
    });

    it('uses the signed-in child\'s category when none is asked for', function () {
        categoryPlan($this->lss, 149);

        $plans = collect(actingAsStudent($this->ammu)->getJson('/api/v1/plans')->json('data'));

        expect($plans->pluck('code')->all())->toContain('LSS_PLAN')->not->toContain('FAMILY')
            ->and($plans->firstWhere('code', 'LSS_PLAN')['exam_category']['code'])->toBe('LSS');
    });

    it('lists every plan, each naming its category, to a visitor', function () {
        categoryPlan($this->lss, 149);

        $plans = collect($this->getJson('/api/v1/plans')->json('data'));

        expect($plans->pluck('code')->all())->toContain('LSS_PLAN')->toContain('FAMILY')
            ->and($plans->firstWhere('code', 'FAMILY')['exam_category'])->toBeNull();
    });
});

describe('checkout', function () {
    it('buys for the child named, from an account token', function () {
        $price = categoryPlan($this->uss, 199);

        actingAsAccount($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $price->id,
            'student_id' => $this->kiran->id,
        ])->assertOk()->assertJsonPath('data.student_id', $this->kiran->id);

        expect(Payment::query()->latest('id')->first())
            ->student_id->toBe($this->kiran->id)
            ->exam_category_id->toBe($this->uss->id);
    });

    it('refuses a plan for another category', function () {
        $price = categoryPlan($this->uss, 199);

        expect(actingAsStudent($this->ammu)->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $price->id]))
            ->toBeErrorEnvelope('PLAN_NOT_FOR_CATEGORY');

        $this->assertDatabaseCount('payments', 0);
    });

    it('will not buy for a child on another account', function () {
        $price = categoryPlan($this->lss, 149);
        $stranger = makeStudent(4);

        actingAsAccount($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $price->id,
            'student_id' => $stranger->id,
        ])->assertNotFound();
    });

    it('will not let one child\'s token buy for a sibling', function () {
        $price = categoryPlan($this->uss, 199);

        actingAsStudent($this->ammu)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $price->id,
            'student_id' => $this->kiran->id,
        ])->assertForbidden();
    });

    it('applies the payment to that child only', function () {
        $price = categoryPlan($this->uss, 199);

        actingAsStudent($this->kiran)->postJson('/api/v1/subscription/checkout', ['plan_price_id' => $price->id])->assertOk();

        app(ApplyPayment::class)(Payment::query()->latest('id')->firstOrFail(), 'pay_test_1');

        expect(subscriptionOf($this->kiran))
            ->status->toBe(SubscriptionStatus::Active)
            ->plan_id->toBe($price->plan_id)
            ->and(subscriptionOf($this->ammu))
            ->status->toBe(SubscriptionStatus::Trialing);
    });
});

describe('the family view', function () {
    it('lists every child with the plan each is on', function () {
        $rows = actingAsAccount($this->account)->getJson('/api/v1/subscriptions')->assertOk()->json('data');

        expect($rows)->toHaveCount(2)
            ->and($rows[0]['student']['name'])->toBe('AMMU')
            ->and($rows[0]['exam_category']['code'])->toBe('LSS')
            ->and($rows[0]['subscription']['status'])->toBe('trialing')
            ->and($rows[1]['student']['name'])->toBe('KIRAN')
            ->and($rows[1]['exam_category']['code'])->toBe('USS');
    });

    it('shows the named child\'s subscription from an account token', function () {
        actingAsAccount($this->account)->getJson('/api/v1/subscription?student_id='.$this->kiran->id)
            ->assertOk()
            ->assertJsonPath('data.student.id', $this->kiran->id)
            ->assertJsonPath('data.exam_category.code', 'USS');
    });
});

describe('the admin panel', function () {
    it('grants one child a plan without touching the sibling', function () {
        $admin = User::factory()->admin()->create();
        $price = categoryPlan($this->uss, 199);

        $this->actingAs($admin)->patch(route('admin.subscriptions.update', $this->account), [
            'student_id' => $this->kiran->id,
            'plan_id' => $price->plan_id,
            'status' => 'active',
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Paid by UPI',
        ])->assertSessionHasNoErrors();

        expect(subscriptionOf($this->kiran)->plan_id)->toBe($price->plan_id)
            ->and(subscriptionOf($this->ammu)->status)->toBe(SubscriptionStatus::Trialing);
    });

    it('refuses a plan for another category', function () {
        $admin = User::factory()->admin()->create();
        $price = categoryPlan($this->uss, 199);

        $this->actingAs($admin)->patch(route('admin.subscriptions.update', $this->account), [
            'student_id' => $this->ammu->id,
            'plan_id' => $price->plan_id,
            'status' => 'active',
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Wrong plan',
        ])->assertSessionHasErrors('plan_id');
    });

    it('shows each child and their plan on the account page', function () {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.subscriptions.show', ['user' => $this->account, 'student' => $this->kiran->id]))
            ->assertOk()
            ->assertSee('KIRAN · USS')
            ->assertSee('AMMU · LSS')
            ->assertSee('value="'.$this->kiran->id.'"', false);
    });
});
