<?php

declare(strict_types=1);

use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/*
 * The landing page is pre-rendered with the plan prices, so a plan or price
 * saved in the panel calls the website's deploy hook to rebuild it.
 */

const HOOK = 'https://api.cloudflare.test/deploy-hooks/abc123';

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(PlanSeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->family = Plan::query()->where('code', 'FAMILY')->firstOrFail();
    $this->price = $this->family->prices()->firstOrFail();

    config(['services.site.rebuild_hook_url' => HOOK]);
    Http::fake([HOOK => Http::response(['success' => true])]);
});

function rebuilds(): int
{
    return count(Http::recorded(fn (Request $request) => $request->url() === HOOK && $request->method() === 'POST'));
}

it('rebuilds the website when an admin changes a price', function () {
    $this->actingAs($this->admin)->put(route('admin.plan-prices.update', $this->price), [
        'plan_id' => $this->family->id,
        'period' => $this->price->period->value,
        'amount_rupees' => 149,
        'is_active' => true,
    ])->assertSessionHasNoErrors();

    expect(rebuilds())->toBe(1);
});

it('rebuilds when a plan is created, renamed or deleted', function () {
    $plan = Plan::query()->create([
        'code' => 'SCHOOL',
        'name' => ['ml' => 'സ്കൂൾ', 'en' => 'School'],
        'included_students' => 1,
        'features' => [],
    ]);
    $plan->update(['name' => ['ml' => 'സ്കൂൾ', 'en' => 'School plan']]);
    $plan->delete();

    expect(rebuilds())->toBe(3);
});

it('starts one build for a whole transaction, not one per row', function () {
    DB::transaction(function () {
        $this->family->update(['order' => 9]);
        $this->family->prices()->get()->each(fn (PlanPrice $p) => $p->update(['amount' => $p->amount + 100]));
    });

    expect(rebuilds())->toBe(1);
});

it('starts nothing when a save changed nothing', function () {
    $this->family->save();
    $this->price->save();

    expect(rebuilds())->toBe(0);
});

it('starts nothing for a transaction that rolled back', function () {
    try {
        DB::transaction(function () {
            $this->price->update(['amount' => 1]);

            throw new RuntimeException('changed my mind');
        });
    } catch (RuntimeException) {
    }

    expect(rebuilds())->toBe(0);
});

it('rebuilds when extra children are switched on or off', function () {
    AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);

    expect(rebuilds())->toBe(1);
});

it('keeps the admin save when the hook fails', function () {
    Http::fake([HOOK => Http::response('down', 503)]);

    $this->actingAs($this->admin)->put(route('admin.plan-prices.update', $this->price), [
        'plan_id' => $this->family->id,
        'period' => $this->price->period->value,
        'amount_rupees' => 149,
        'is_active' => true,
    ])->assertRedirect(route('admin.plan-prices.index'));

    expect($this->price->fresh()->amount)->toBe(14900);
});

it('calls nothing when no hook is configured', function () {
    config(['services.site.rebuild_hook_url' => null]);

    $this->price->update(['amount' => 12300]);

    expect(rebuilds())->toBe(0);
});
