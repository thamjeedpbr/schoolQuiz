<?php

declare(strict_types=1);

use App\Models\Grade;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Student;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Extra child slots - children beyond what a plan includes - are retired: every
 * child carries their own plan, so there is no family plan to add a child to.
 * Nothing prices, sells or grants one, whatever the old setting says.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    $this->postJson('/api/v1/auth/register', [
        'name' => 'Reshma',
        'student_name' => 'Ammu',
        'phone' => '9847000303',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => Grade::query()->where('number', 4)->value('id'),
    ])->assertCreated();

    $this->account = User::query()->where('phone', '9847000303')->firstOrFail();
    $this->yearly = PlanPrice::query()
        ->whereRelation('plan', 'code', 'FAMILY')
        ->where('period', 'yearly')
        ->firstOrFail();
});

it('is off by default', function () {
    expect(AppSettings::extraStudentsEnabled())->toBeFalse();
});

describe('while off', function () {
    it('shows no extra-child price on the plans', function () {
        $plan = collect($this->getJson('/api/v1/plans')->assertOk()->json('data'))
            ->firstWhere('code', 'FAMILY');

        expect($plan['extra_students_available'])->toBeFalse()
            ->and($plan['prices'][0]['extra_student_amount'])->toBeNull()
            ->and($plan['prices'][0]['extra_student_display'])->toBeNull()
            ->and($plan['prices'][0]['base_extra_student_amount'])->toBeNull();
    });

    it('refuses a checkout with extra children, and writes no payment', function () {
        $response = $this->actingAs($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $this->yearly->id,
            'extra_students' => 1,
        ]);

        expect($response)->toBeErrorEnvelope('EXTRA_STUDENTS_UNAVAILABLE');
        $this->assertDatabaseCount('payments', 0);
    });

    it('still sells the plan on its own', function () {
        $this->actingAs($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $this->yearly->id,
            'extra_students' => 0,
        ])->assertOk()->assertJsonPath('data.amount', $this->yearly->amount);
    });

    it('does not offer a slot when the account is full', function () {
        config(['quiz.subscription.max_students' => 2]);
        Student::factory()->forAccount($this->account)->inGrade(6)->create();

        $response = $this->actingAs($this->account)->postJson('/api/v1/students', [
            'name' => 'Third',
            'grade_id' => Grade::query()->where('number', 5)->value('id'),
        ]);

        expect($response)->toBeErrorEnvelope('STUDENT_LIMIT_REACHED');
        expect($response->json('can_add_slot'))->toBeFalse()
            ->and($response->json('message'))->not->toContain('Add a slot');
    });

});

describe('with the old setting left on', function () {
    beforeEach(function () {
        AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);
    });

    it('still prices and sells no extra child', function () {
        $plan = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'FAMILY');

        expect(AppSettings::extraStudentsEnabled())->toBeFalse()
            ->and($plan['extra_students_available'])->toBeFalse();

        expect($this->actingAs($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $this->yearly->id,
            'extra_students' => 1,
        ]))->toBeErrorEnvelope('EXTRA_STUDENTS_UNAVAILABLE');
    });
});

describe('in the panel', function () {
    beforeEach(function () {
        $this->admin = User::factory()->admin()->create();
    });

    it('is no longer offered under Settings', function () {
        $this->actingAs($this->admin)->get(route('admin.settings.index'))
            ->assertOk()->assertDontSee('extra_students_enabled');
    });

    it('hides the extra-child fields and keeps what is stored', function () {
        $this->actingAs($this->admin)->get(route('admin.plan-prices.edit', $this->yearly))
            ->assertOk()->assertDontSee('extra_student_rupees');

        $stored = $this->yearly->extra_student_amount;

        $this->actingAs($this->admin)->put(route('admin.plan-prices.update', $this->yearly), [
            'plan_id' => $this->yearly->plan_id,
            'period' => 'yearly',
            'amount_rupees' => '999',
            'extra_student_rupees' => '1',
            'is_active' => 1,
        ])->assertSessionHasNoErrors();

        expect($this->yearly->fresh()->amount)->toBe(99900)
            ->and($this->yearly->fresh()->extra_student_amount)->toBe($stored);
    });

    it('does not let an administrator grant extra slots', function () {
        $this->actingAs($this->admin)->get(route('admin.subscriptions.show', $this->account))
            ->assertOk()->assertDontSee('name="extra_students"', false);

        $this->actingAs($this->admin)->patch(route('admin.subscriptions.update', $this->account), [
            'student_id' => $this->account->defaultStudent()->id,
            'plan_id' => Plan::query()->where('code', 'FAMILY')->value('id'),
            'status' => 'active',
            'extra_students' => 3,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Bank transfer',
        ])->assertSessionHasNoErrors();

        expect(subscriptionOf($this->account)->extra_students)->toBe(0);
    });
});
