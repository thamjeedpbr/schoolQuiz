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
 * Extra child slots - children beyond what a plan includes - are a switch under
 * System -> Settings, off by default. Off: nothing prices, sells or grants one,
 * and slots a family already has are still honoured.
 */

beforeEach(function () {
    // One account is one student today (`max_students` = 1). These cover what
    // happens when that cap is lifted; OneStudentPerAccountTest covers the cap.
    config(['quiz.subscription.max_students' => null]);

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

    it('does not offer a slot when the plan is full', function () {
        Student::factory()->forAccount($this->account)->inGrade(6)->create();

        $response = $this->actingAs($this->account)->postJson('/api/v1/students', [
            'name' => 'Third',
            'grade_id' => Grade::query()->where('number', 5)->value('id'),
        ]);

        expect($response)->toBeErrorEnvelope('STUDENT_LIMIT_REACHED');
        expect($response->json('can_add_slot'))->toBeFalse()
            ->and($response->json('message'))->not->toContain('Add a slot');
    });

    it('still honours a slot the family already has', function () {
        Student::factory()->forAccount($this->account)->inGrade(6)->create();
        $this->account->subscription->forceFill(['extra_students' => 1])->save();

        $this->actingAs($this->account->fresh())->postJson('/api/v1/students', [
            'name' => 'Third',
            'grade_id' => Grade::query()->where('number', 5)->value('id'),
        ])->assertCreated();
    });
});

describe('while on', function () {
    beforeEach(function () {
        AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);
    });

    it('shows the extra-child price and sells it', function () {
        $plan = collect($this->getJson('/api/v1/plans')->json('data'))->firstWhere('code', 'FAMILY');

        expect($plan['extra_students_available'])->toBeTrue()
            ->and($plan['prices'][0]['extra_student_amount'])->toBeInt();

        $this->actingAs($this->account)->postJson('/api/v1/subscription/checkout', [
            'plan_price_id' => $this->yearly->id,
            'extra_students' => 1,
        ])->assertOk()->assertJsonPath('data.amount', $this->yearly->totalFor(1));
    });

    it('offers a slot when the plan is full', function () {
        Student::factory()->forAccount($this->account)->inGrade(6)->create();

        $response = $this->actingAs($this->account)->postJson('/api/v1/students', [
            'name' => 'Third',
            'grade_id' => Grade::query()->where('number', 5)->value('id'),
        ]);

        expect($response->json('can_add_slot'))->toBeTrue();
    });
});

describe('in the panel', function () {
    beforeEach(function () {
        $this->admin = User::factory()->admin()->create();
    });

    it('is switched on and off from Settings', function () {
        $this->actingAs($this->admin)->get(route('admin.settings.index'))
            ->assertOk()->assertSee('extra_students_enabled');

        $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'extra_students_enabled' => '1',
        ])->assertRedirect();

        expect(AppSettings::extraStudentsEnabled())->toBeTrue();

        $this->actingAs($this->admin)->put(route('admin.settings.update'), [
            'show_answer_explanations' => '0',
            'extra_students_enabled' => '0',
        ])->assertRedirect();

        expect(AppSettings::extraStudentsEnabled())->toBeFalse();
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
            'plan_id' => Plan::query()->where('code', 'FAMILY')->value('id'),
            'status' => 'active',
            'extra_students' => 3,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Bank transfer',
        ])->assertSessionHasNoErrors();

        expect($this->account->fresh()->subscription->extra_students)->toBe(0);
    });
});
