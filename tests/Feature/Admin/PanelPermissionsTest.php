<?php

declare(strict_types=1);

use App\Models\Badge;
use App\Models\Banner;
use App\Models\District;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Plan;
use App\Models\PlanPrice;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Reward;
use App\Models\School;
use App\Models\State;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SupportTicket;
use App\Models\Topic;
use App\Models\User;
use App\Services\Mcp\PanelForm;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;

/*
 * Who changes what in the panel: AdminPolicy, enforced on the routes. Content
 * editors keep classes, subjects, topics, questions and question groups; what
 * reaches every student at once, and money, is for administrators.
 */

beforeEach(function () {
    $this->seed([
        RoleSeeder::class, TaxonomySeeder::class,
        ExamCategorySeeder::class, GamificationSeeder::class, PlanSeeder::class,
    ]);
    School::factory()->create();
    Banner::factory()->create();
    Topic::query()->create(['subject_id' => Subject::query()->firstOrFail()->id, 'name' => ['ml' => 'ഭിന്നസംഖ്യകൾ', 'en' => 'Fractions']]);

    $this->admin = User::factory()->admin()->create();
    $this->editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
});

/** A record the screen shows: the levels and banners of the category worked on. */
function screenRecord(string $model): Model
{
    return $model::query()->firstOrFail();
}

dataset('administrator screens', [
    'exam categories' => ['exam-categories', ExamCategory::class],
    'banners' => ['banners', Banner::class],
    'levels' => ['levels', Level::class],
    'badges' => ['badges', Badge::class],
    'rewards' => ['rewards', Reward::class],
    'schools' => ['schools', School::class],
    'states' => ['states', State::class],
    'districts' => ['districts', District::class],
    'sub-districts' => ['sub-districts', SubDistrict::class],
]);

dataset('editor screens', [
    'classes' => ['grades', Grade::class],
    'subjects' => ['subjects', Subject::class],
    'topics' => ['topics', Topic::class],
]);

it('is changed by administrators and only read by editors', function (string $screen, string $model) {
    $record = screenRecord($model);
    $before = $record->getRawOriginal();
    $count = $model::query()->count();
    $create = route("admin.{$screen}.create");
    $edit = route("admin.{$screen}.edit", $record);

    $this->actingAs($this->editor);

    $this->get($create)->assertForbidden();
    $this->get($edit)->assertForbidden();
    $this->post(route("admin.{$screen}.store"))->assertForbidden();
    $this->put(route("admin.{$screen}.update", $record))->assertForbidden();
    $this->delete(route("admin.{$screen}.destroy", $record))->assertForbidden();

    expect($model::query()->count())->toBe($count)
        ->and($record->fresh()->getRawOriginal())->toEqual($before);

    // The listing opens, without the controls that would only be refused.
    $this->get(route("admin.{$screen}.index"))->assertOk()
        ->assertDontSee($create)->assertDontSee('/edit"', false)->assertDontSee('Delete this permanently?');

    $this->actingAs($this->admin);

    $this->get(route("admin.{$screen}.index"))->assertOk()->assertSee($create)->assertSee('/edit"', false);
    $this->get($create)->assertOk();
    $this->get($edit)->assertOk();
    // Refused by the form's own rules, so past the permission check.
    $this->post(route("admin.{$screen}.store"))->assertRedirect()->assertSessionHasErrors();
    $this->put(route("admin.{$screen}.update", $record))->assertRedirect()->assertSessionHasErrors();
    expect($this->delete(route("admin.{$screen}.destroy", $record))->status())->not->toBe(403);
})->with('administrator screens');

it('saves a reward for an administrator and not for an editor', function () {
    $reward = Reward::query()->firstOrFail();
    $form = [...PanelForm::values($reward), 'coins' => 777];

    $this->actingAs($this->editor)->put(route('admin.rewards.update', $reward), $form)->assertForbidden();
    expect($reward->fresh()->payload['coins'])->not->toBe(777);

    $this->actingAs($this->admin)->put(route('admin.rewards.update', $reward), $form)
        ->assertRedirect(route('admin.rewards.index'))->assertSessionHasNoErrors();
    expect($reward->fresh()->payload['coins'])->toBe(777);
});

it('keeps the banner picture for administrators', function () {
    $url = route('admin.banners.image.destroy', Banner::query()->firstOrFail());

    $this->actingAs($this->editor)->delete($url)->assertForbidden();
    $this->actingAs($this->admin)->delete($url)->assertRedirect();
});

it('closes the selling screens to editors, reading included', function () {
    $student = makeStudent();
    $plan = screenRecord(Plan::class);
    $price = screenRecord(PlanPrice::class);
    $pages = [
        route('admin.subscriptions.index'), route('admin.subscriptions.show', $student->account),
        route('admin.plans.index'), route('admin.plans.create'), route('admin.plans.edit', $plan),
        route('admin.plan-prices.index'), route('admin.plan-prices.create'), route('admin.plan-prices.edit', $price),
    ];
    $links = [route('admin.subscriptions.index'), route('admin.plans.index'), route('admin.plan-prices.index')];

    $this->actingAs($this->editor);

    foreach ($pages as $page) {
        $this->get($page)->assertForbidden();
    }
    foreach (['plans' => $plan, 'plan-prices' => $price] as $screen => $record) {
        $this->post(route("admin.{$screen}.store"))->assertForbidden();
        $this->put(route("admin.{$screen}.update", $record))->assertForbidden();
        $this->delete(route("admin.{$screen}.destroy", $record))->assertForbidden();
        expect($record->fresh())->not->toBeNull();
    }
    // No door to them either: not in the menu, nor on a student's page.
    foreach ([route('admin.dashboard'), route('admin.users.show', $student)] as $page) {
        $this->get($page)->assertOk()->assertDontSee($links)->assertDontSee('Selling');
    }

    $this->actingAs($this->admin);

    foreach ($pages as $page) {
        $this->get($page)->assertOk();
    }
    foreach (['plans' => $plan, 'plan-prices' => $price] as $screen => $record) {
        $this->post(route("admin.{$screen}.store"))->assertRedirect()->assertSessionHasErrors();
        $this->put(route("admin.{$screen}.update", $record))->assertRedirect()->assertSessionHasErrors();
        expect($this->delete(route("admin.{$screen}.destroy", $record))->status())->not->toBe(403);
    }
    $this->get(route('admin.dashboard'))->assertSee($links)->assertSee('Selling');
    $this->get(route('admin.users.show', $student))->assertSee(route('admin.subscriptions.show', $student->account));
});

it('lets only an administrator grant a subscription', function () {
    $student = makeStudent();
    $url = route('admin.subscriptions.update', $student->account);
    $form = [
        'student_id' => $student->id, 'status' => 'active',
        'ends_at' => now()->addYear()->toDateString(), 'reason' => 'Bank transfer',
    ];

    $this->actingAs($this->editor)->patch($url, $form)->assertForbidden();
    expect(subscriptionOf($student)->status->value)->not->toBe('active');

    $this->actingAs($this->admin)->patch($url, $form)->assertRedirect()->assertSessionHasNoErrors();
    expect(subscriptionOf($student)->status->value)->toBe('active');
});

describe('what editors keep', function () {
    it('opens and saves classes, subjects and topics', function (string $screen, string $model) {
        $record = screenRecord($model);
        $this->actingAs($this->editor);

        $this->get(route("admin.{$screen}.index"))->assertOk()
            ->assertSee(route("admin.{$screen}.create"))->assertSee('/edit"', false);
        $this->get(route("admin.{$screen}.create"))->assertOk();
        $this->get(route("admin.{$screen}.edit", $record))->assertOk();
        $this->post(route("admin.{$screen}.store"))->assertRedirect()->assertSessionHasErrors();

        $name = ['ml' => 'പുതിയത്', 'en' => 'Renamed by an editor'];
        $this->put(route("admin.{$screen}.update", $record), [...PanelForm::values($record), 'name' => $name])
            ->assertRedirect(route("admin.{$screen}.index"))->assertSessionHasNoErrors();
        expect($record->fresh()->translate('name', 'en'))->toBe('Renamed by an editor');
    })->with('editor screens');

    it('opens and submits questions and question groups', function () {
        $question = Question::factory()->create();
        $group = QuestionGroup::factory()->create();
        $this->actingAs($this->editor);

        foreach (['questions' => $question, 'question-groups' => $group] as $screen => $record) {
            $this->get(route("admin.{$screen}.index"))->assertOk()->assertSee(route("admin.{$screen}.create"));
            $this->get(route("admin.{$screen}.create"))->assertOk();
            $this->get(route("admin.{$screen}.edit", $record))->assertOk();
            $this->post(route("admin.{$screen}.store"))->assertRedirect()->assertSessionHasErrors();
            // Every field of a question is optional on an update.
            $this->put(route("admin.{$screen}.update", $record))->assertRedirect();
        }
    });

    it('suspends and restores a student', function () {
        $student = makeStudent();
        $this->actingAs($this->editor);

        $this->get(route('admin.users.show', $student))->assertOk()->assertSee(route('admin.users.status', $student));

        foreach (['suspended', 'active'] as $status) {
            $this->patch(route('admin.users.status', $student), ['status' => $status])->assertRedirect();
            expect($student->fresh()->status->value)->toBe($status);
        }
    });

    it('answers the help desk', function () {
        $student = makeStudent();
        $ticket = SupportTicket::query()->create([
            'student_id' => $student->id, 'user_id' => $student->user_id, 'category' => 'other', 'status' => 'new',
        ]);
        $this->actingAs($this->editor);

        $this->get(route('admin.support.index'))->assertOk();
        $this->get(route('admin.support.show', $ticket))->assertOk();
        $this->patch(route('admin.support.status', $ticket), ['status' => 'resolved'])->assertRedirect();
        expect($ticket->fresh()->status->value)->toBe('resolved');
    });
});

it('has decided who may use every panel route that changes something', function () {
    // Open to every panel user, or checked per record inside the controller. A
    // new write route belongs behind an ability, or here on purpose.
    $open = [
        'admin.login.attempt', 'admin.logout', 'admin.working-category', 'admin.users.status',
        'admin.questions.*', 'admin.question-groups.*', 'admin.ai.*', 'admin.support.*', 'admin.mcp.*',
    ];

    $undecided = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'admin.'))
        ->reject(fn ($route) => $route->methods() === ['GET', 'HEAD'])
        ->reject(fn ($route) => $route->named(...$open))
        ->reject(fn ($route) => collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'can:')))
        ->map(fn ($route) => $route->getName())
        ->values()->all();

    expect($undecided)->toBe([]);
});

it('gives the AI connector the same answer as the panel, for every role', function () {
    $owner = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['super_admin']));
    $family = makeStudent()->account;

    // [super admin, admin, editor, family]
    $expected = [
        ...array_fill_keys([Grade::class, Subject::class, Topic::class], [true, true, true, false]),
        ...array_fill_keys([
            ExamCategory::class, Banner::class, Level::class, Badge::class, Reward::class, School::class,
            State::class, District::class, SubDistrict::class, Plan::class, PlanPrice::class, Subscription::class,
        ], [true, true, false, false]),
    ];

    foreach ($expected as $model => $answers) {
        $users = [$owner, $this->admin, $this->editor, $family];

        expect(array_map(fn (User $u) => $u->can('manage-records', $model), $users))->toBe($answers, $model)
            ->and(array_map(fn (User $u) => PanelForm::allows($u, $model), $users))->toBe($answers, $model);
    }
});
