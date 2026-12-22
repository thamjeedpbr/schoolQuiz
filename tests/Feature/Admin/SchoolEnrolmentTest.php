<?php

declare(strict_types=1);

use App\Enums\SubscriptionStatus;
use App\Models\District;
use App\Models\School;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\SubDistrict;
use App\Models\User;
use App\Services\Reports\Enrolment;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * Registered / joined / paid / trial / active counts on the schools list and
 * on every level of geography above it.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->admin = User::factory()->admin()->create();

    $subDistricts = SubDistrict::query()->with('district')->orderBy('id')->get();
    $this->here = $subDistricts->first();
    // A sub-district in a different district, so district counts can be told apart.
    $this->there = $subDistricts->first(fn (SubDistrict $s) => $s->district_id !== $this->here->district_id);

    $this->school = School::factory()->in($this->here)->create(['name_en' => 'Alpha LPS']);
    $this->other = School::factory()->in($this->there)->create(['name_en' => 'Beta UPS']);
    $this->empty = School::factory()->in($this->here)->create(['name_en' => 'Gamma HS']);
});

/** A child at a school, with the account's subscription set to $status (null = none at all). */
function enrolled(School $school, ?SubscriptionStatus $status, array $attributes = [], bool $expired = false): Student
{
    $student = makeStudent(4, ['school_id' => $school->id, ...$attributes]);

    $subscription = $student->account->subscription()->firstOrFail();
    if ($status === null) {
        Subscription::query()->where('user_id', $student->user_id)->delete();
    } else {
        $subscription->update(['status' => $status, 'ends_at' => $expired ? now()->subDay() : now()->addMonth()]);
    }

    return $student->refresh();
}

it('counts registered, joined, paid, trial and active students per school', function () {
    enrolled($this->school, SubscriptionStatus::Active, ['total_answered' => 12, 'last_active_at' => now()->subDay()]);
    enrolled($this->school, SubscriptionStatus::Cancelled, ['total_answered' => 3, 'last_active_at' => now()->subDays(20)]);
    enrolled($this->school, SubscriptionStatus::Trialing, ['total_answered' => 0]);
    enrolled($this->school, SubscriptionStatus::Active, [], expired: true);   // lapsed: not paid
    enrolled($this->school, null);                                             // never subscribed
    enrolled($this->school, SubscriptionStatus::Active, ['status' => 'deleted']); // not counted at all
    enrolled($this->other, SubscriptionStatus::Active, ['total_answered' => 1]);

    $rows = (new Enrolment(7))->perGroup('school_id')->get()->keyBy('group_id');

    expect((array) $rows[$this->school->id])->toMatchArray([
        'registered' => 5, 'joined' => 2, 'paid' => 2, 'trial' => 1, 'active' => 1,
    ])
        ->and((int) $rows[$this->other->id]->registered)->toBe(1)
        ->and($rows->has($this->empty->id))->toBeFalse();

    // A wider window takes in the child seen twenty days ago.
    $wide = (new Enrolment(30))->perGroup('school_id')->get()->keyBy('group_id');
    expect((int) $wide[$this->school->id]->active)->toBe(2);
});

it('counts a family that signed in, but has not answered yet, as active', function () {
    $student = enrolled($this->school, SubscriptionStatus::Trialing);
    $student->account->forceFill(['last_active_at' => now()->subHour()])->save();

    $row = (new Enrolment(1))->perGroup('school_id')->get()->firstWhere('group_id', $this->school->id);

    expect((int) $row->active)->toBe(1);
});

it('counts only students registered inside the chosen dates', function () {
    enrolled($this->school, SubscriptionStatus::Trialing)->forceFill(['created_at' => now()->subMonths(2)])->save();
    enrolled($this->school, SubscriptionStatus::Trialing);

    $recent = Enrolment::fromInput(['joined_from' => now()->subWeek()->format('Y-m-d')]);
    $row = $recent->perGroup('school_id')->get()->firstWhere('group_id', $this->school->id);

    expect((int) $row->registered)->toBe(1);
});

it('shows the counts on the schools list, and filters and sorts by them', function () {
    enrolled($this->school, SubscriptionStatus::Active, ['total_answered' => 5]);
    enrolled($this->school, SubscriptionStatus::Trialing);
    enrolled($this->other, SubscriptionStatus::Trialing);

    $this->actingAs($this->admin)
        ->get(route('admin.schools.index', ['order' => 'registered']))
        ->assertOk()
        ->assertSeeInOrder(['Alpha LPS', 'Beta UPS', 'Gamma HS'])
        ->assertSee('From registered to paying')
        ->assertViewHas('totals', fn (array $t) => $t['registered'] === 3 && $t['paid'] === 1
            && $t['trial'] === 2 && $t['places'] === 3 && $t['places_with_students'] === 2);

    $this->actingAs($this->admin)
        ->get(route('admin.schools.index', ['students' => 'without']))
        ->assertOk()
        ->assertSee('Gamma HS')
        ->assertDontSee('Alpha LPS');

    $this->actingAs($this->admin)
        ->get(route('admin.schools.index', ['students' => 'paid']))
        ->assertSee('Alpha LPS')
        ->assertDontSee('Beta UPS');

    // The geography filters narrow the list and the totals together.
    $this->actingAs($this->admin)
        ->get(route('admin.schools.index', ['district_id' => $this->there->district_id]))
        ->assertSee('Beta UPS')
        ->assertDontSee('Alpha LPS')
        ->assertViewHas('totals', fn (array $t) => $t['registered'] === 1);

    $this->actingAs($this->admin)
        ->get(route('admin.schools.index', ['sub_district_id' => $this->here->id, 'search' => 'Gamma']))
        ->assertSee('Gamma HS')
        ->assertDontSee('Alpha LPS');
});

it('shows the counts on the sub-district, district and state lists', function () {
    enrolled($this->school, SubscriptionStatus::Active, ['total_answered' => 5]);
    enrolled($this->school, SubscriptionStatus::Trialing);
    enrolled($this->other, SubscriptionStatus::Trialing);

    $district = District::query()->findOrFail($this->here->district_id);

    $this->actingAs($this->admin)
        ->get(route('admin.districts.index', ['students' => 'with', 'order' => 'registered']))
        ->assertOk()
        ->assertSeeInOrder([$district->name_en, $this->there->district->name_en])
        ->assertViewHas('totals', fn (array $t) => $t['registered'] === 3 && $t['places_with_students'] === 2);

    $this->actingAs($this->admin)
        ->get(route('admin.sub-districts.index', ['district_id' => $district->id, 'students' => 'with']))
        ->assertOk()
        ->assertSee($this->here->name_en)
        ->assertViewHas('totals', fn (array $t) => $t['registered'] === 2 && $t['paid'] === 1);

    $this->actingAs($this->admin)
        ->get(route('admin.states.index'))
        ->assertOk()
        ->assertViewHas('totals', fn (array $t) => $t['registered'] === 3 && $t['joined'] === 1);
});
