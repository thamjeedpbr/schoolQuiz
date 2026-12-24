<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Medium;
use App\Models\AiModel;
use App\Models\Badge;
use App\Models\Banner;
use App\Models\DailyUserStat;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\School;
use App\Models\StorageConnection;
use App\Models\Student;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    // One account is one student today (`max_students` = 1). These cover what
    // happens when that cap is lifted; OneStudentPerAccountTest covers the cap.
    config(['quiz.subscription.max_students' => null]);

    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create(['password' => 'secret123']);
});

describe('access', function () {
    it('sends a guest to the login screen', function () {
        $this->get('/admin')->assertRedirect(route('admin.login'));
    });

    it('signs an admin in and out', function () {
        $this->post(route('admin.login.attempt'), [
            'email' => $this->admin->email,
            'password' => 'secret123',
        ])->assertRedirect(route('admin.dashboard'));

        $this->assertAuthenticatedAs($this->admin);

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertGuest();
    });

    it('gives the same message whether the account is missing or the password is wrong', function () {
        $missing = $this->from(route('admin.login'))->post(route('admin.login.attempt'), [
            'email' => 'ghost@example.com', 'password' => 'whatever',
        ]);
        $wrong = $this->from(route('admin.login'))->post(route('admin.login.attempt'), [
            'email' => $this->admin->email, 'password' => 'whatever',
        ]);

        $missing->assertSessionHasErrors('email');
        $wrong->assertSessionHasErrors('email');

        // The wording must not reveal which of the two failed.
        expect($missing->getSession()->get('errors')->first('email'))
            ->toBe($wrong->getSession()->get('errors')->first('email'));
    });

    it('refuses a student, even with the right password', function () {
        $student = tap(User::factory()->create(['password' => 'secret123']), fn ($u) => $u->assignRole('student'));

        $this->from(route('admin.login'))
            ->post(route('admin.login.attempt'), ['email' => $student->email, 'password' => 'secret123'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    });

    it('blocks a signed-in student from admin pages', function () {
        $account = makeStudent(4)->account;

        $this->actingAs($account)->get('/admin')->assertForbidden();
    });
});

describe('every screen loads', function () {
    it('renders each listing', function (string $route) {
        $this->actingAs($this->admin)->get(route($route))->assertOk();
    })->with([
        'admin.dashboard',
        'admin.questions.index',
        'admin.grades.index',
        'admin.subjects.index',
        'admin.topics.index',
        'admin.exam-categories.index',
        'admin.question-groups.index',
        'admin.schools.index',
        'admin.states.index',
        'admin.districts.index',
        'admin.sub-districts.index',
        'admin.levels.index',
        'admin.badges.index',
        'admin.rewards.index',
        'admin.users.index',
        'admin.reports.leaderboards',
        'admin.reports.subjects',
        'admin.reports.schools',
        'admin.reports.question-quality',
        'admin.settings.index',
    ]);

    it('keeps the subject report up when a subject has been deleted', function () {
        // Subjects are hard-deleted but their daily stats stay behind, so the
        // report meets subject ids that no longer exist.
        DailyUserStat::query()->create([
            'student_id' => makeStudent(4)->id,
            'stat_date' => now()->toDateString(),
            'subject_id' => 999999,
            'points' => 10, 'answered' => 3, 'correct' => 2, 'wrong' => 1, 'time_spent_ms' => 0,
        ]);

        $this->actingAs($this->admin)->get(route('admin.reports.subjects'))
            ->assertOk()
            ->assertSee('Deleted subject (#999999)');
    });

    it('renders each create form', function (string $route) {
        $this->actingAs($this->admin)->get(route($route))->assertOk();
    })->with([
        'admin.questions.create',
        'admin.questions.bulk',
        'admin.grades.create',
        'admin.subjects.create',
        'admin.topics.create',
        'admin.exam-categories.create',
        'admin.question-groups.create',
        'admin.schools.create',
        'admin.states.create',
        'admin.districts.create',
        'admin.sub-districts.create',
        'admin.levels.create',
        'admin.badges.create',
        'admin.rewards.create',
        'admin.settings.storage.create',
    ]);

    /**
     * Every edit screen, discovered from the router rather than listed by hand -
     * a new admin resource is covered the day it is registered.
     *
     * The shared CrudController cannot use implicit route-model binding (its model
     * is only known at runtime), so nothing but an actual request proves the record
     * is resolved. This sweep is what catches a screen that 500s on edit.
     */
    it('renders each edit form', function () {
        $this->seed(PlanSeeder::class);
        School::factory()->create();
        makeStudent();
        Question::factory()->create();
        AiModel::factory()->create();
        Banner::factory()->create();
        QuestionGroup::factory()->create();
        StorageConnection::factory()->create();
        Topic::query()->create([
            'subject_id' => Subject::query()->value('id'),
            'grade_id' => Grade::query()->value('id'),
            'name' => ['ml' => 'ഭിന്നസംഖ്യകൾ', 'en' => 'Fractions'],
        ]);

        $editRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with((string) $route->getName(), 'admin.')
                && str_ends_with((string) $route->getName(), '.edit'));

        expect($editRoutes)->not->toBeEmpty();

        foreach ($editRoutes as $route) {
            $controller = app($route->getController()::class);

            // CrudController screens declare their model; the bespoke ones type-hint it.
            /** @var class-string<Model> $model */
            $model = method_exists($controller, 'model')
                ? Closure::bind(fn () => $this->model(), $controller, $controller::class)()
                : (new ReflectionMethod($controller, 'edit'))->getParameters()[0]->getType()?->getName();

            $record = $model::query()->first();

            expect($record)->not->toBeNull("no {$model} row to open {$route->getName()} with");

            $this->actingAs($this->admin)
                ->get(route($route->getName(), $record))
                ->assertOk();
        }
    });

    /** Edit resolves the record; update and delete must resolve the same one. */
    it('updates and deletes through the shared CRUD screens', function () {
        $level = Level::query()->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('admin.levels.update', $level), [
                'level_number' => $level->level_number,
                'xp_required' => 42,
                'title' => ['ml' => 'പുതിയ പേര്', 'en' => 'Renamed'],
            ])
            ->assertRedirect(route('admin.levels.index'));

        expect($level->refresh()->xp_required)->toBe(42);

        $this->actingAs($this->admin)
            ->delete(route('admin.levels.destroy', $level))
            ->assertRedirect(route('admin.levels.index'));

        expect(Level::query()->find($level->id))->toBeNull();
    });

    /** ExamCategoryController overrides update; the pivot must still save. */
    it('updates an exam category and its classes', function () {
        $category = ExamCategory::query()->firstOrFail();
        $grade = Grade::query()->where('number', 4)->firstOrFail();

        $this->actingAs($this->admin)
            ->put(route('admin.exam-categories.update', $category), [
                'code' => $category->code,
                'name' => ['ml' => 'എൽ.എസ്.എസ്', 'en' => 'LSS'],
                'order' => $category->order,
                'grades' => [$grade->id],
            ])
            ->assertRedirect(route('admin.exam-categories.index'));

        expect($category->refresh()->grades->pluck('id')->all())->toBe([$grade->id]);
    });

    it('builds a question group: create, attach, reorder, detach', function () {
        $questions = Question::factory()->count(3)->medium(Medium::Malayalam)->create();

        // Creating lands on the edit screen, because a group with no questions
        // in it is not finished.
        $this->actingAs($this->admin)
            ->post(route('admin.question-groups.store'), [
                'type' => 'read_and_answer',
                'medium' => 'ml',
                'name' => 'The Kingfisher',
                'reference_text' => 'The kingfisher waited on the low branch.',
                'order' => 0,
                'is_active' => true,
            ])
            ->assertRedirect();

        $group = QuestionGroup::query()->firstOrFail();

        expect($group->name)->toBe('The Kingfisher')
            ->and($group->created_by)->toBe($this->admin->id);

        $this->actingAs($this->admin)
            ->post(route('admin.question-groups.questions.attach', $group), [
                'questions' => $questions->pluck('id')->all(),
            ])
            ->assertRedirect();

        expect($group->questions()->count())->toBe(3);

        // Reordering moves the last question to the front.
        $last = $questions->last();

        $this->actingAs($this->admin)
            ->post(route('admin.question-groups.questions.reorder', $group), [
                'order' => [$last->id => 0] + $questions->take(2)
                    ->mapWithKeys(fn ($q, $i) => [$q->id => $i + 1])->all(),
            ])
            ->assertRedirect();

        expect($group->questions()->first()->id)->toBe($last->id);

        $this->actingAs($this->admin)
            ->delete(route('admin.question-groups.questions.detach', $group), [
                'question_id' => $last->id,
            ])
            ->assertRedirect();

        expect($group->questions()->count())->toBe(2);
    });

    it('offers only the sets matching the question\'s medium on its form', function () {
        QuestionGroup::factory()->create(['medium' => Medium::Malayalam, 'name' => 'Malayalam set']);
        QuestionGroup::factory()->create(['medium' => Medium::English, 'name' => 'English set']);

        $question = Question::factory()->medium(Medium::Malayalam)->create();

        $this->actingAs($this->admin)
            ->get(route('admin.questions.edit', $question))
            ->assertOk()
            ->assertSee('Question set')
            ->assertSee('Malayalam set')
            // A set in the other medium would never be served with this question,
            // so it is not offered at all.
            ->assertDontSee('English set');
    });

    it('puts a question in a set from the question form, and takes it out again', function () {
        $group = QuestionGroup::factory()->create(['medium' => Medium::Malayalam]);
        $question = Question::factory()->medium(Medium::Malayalam)->create();

        $payload = fn (array $extra = []): array => [
            'medium' => 'ml',
            'grade_id' => Grade::query()->where('number', 4)->value('id'),
            'subject_id' => Subject::query()->where('code', 'MATHS')->value('id'),
            'type' => 'mcq',
            'difficulty' => 'easy',
            'body' => 'Which set does this belong to?',
            'status' => 'draft',
            'options' => [
                ['body' => 'One', 'is_correct' => true],
                ['body' => 'Two', 'is_correct' => false],
            ],
            ...$extra,
        ];

        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), $payload([
                'groups_shown' => '1',
                'question_group_id' => $group->id,
            ]))
            ->assertRedirect();

        expect($question->groups()->pluck('question_groups.id')->all())->toBe([$group->id]);

        // "— Not in a set —" posts an empty value - the marker is what makes
        // that mean "none" rather than "not sent".
        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), $payload(['groups_shown' => '1']))
            ->assertRedirect();

        expect($question->groups()->count())->toBe(0);
    });

    it('leaves the sets alone when the form did not offer them', function () {
        $group = QuestionGroup::factory()->create(['medium' => Medium::Malayalam]);
        $question = Question::factory()->medium(Medium::Malayalam)->create();
        $question->groups()->attach($group->id, ['order' => 0]);

        // No marker: a partial update must not silently empty the list.
        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), ['body' => 'Just a wording fix?'])
            ->assertRedirect();

        expect($question->groups()->count())->toBe(1);
    });

    it('refuses to put a question in a set of another medium', function () {
        // The server will not serve that pairing, so the form says so now rather
        // than letting an editor wonder later why it never appears.
        $english = QuestionGroup::factory()->create(['medium' => Medium::English]);
        $question = Question::factory()->medium(Medium::Malayalam)->create();

        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), [
                'groups_shown' => '1',
                'question_group_id' => $english->id,
            ])
            ->assertSessionHasErrors('question_group_id');

        expect($question->groups()->count())->toBe(0);
    });

    it('renders the group edit screen with results and attached rows', function () {
        // The router sweep only opens this screen with no filter, so the two
        // branches that actually render rows - the attached list and the search
        // results - are only exercised here.
        $group = QuestionGroup::factory()->create(['medium' => Medium::Malayalam]);
        $attached = Question::factory()->medium(Medium::Malayalam)->create();
        $group->questions()->attach($attached->id, ['order' => 0]);

        Question::factory()->medium(Medium::Malayalam)->create(['body' => 'A findable question?']);

        $response = $this->actingAs($this->admin)
            ->get(route('admin.question-groups.edit', $group).'?search=findable');

        $response->assertOk()
            ->assertSee('A findable question?')
            ->assertSee(Str::limit($attached->body, 140));
    });

    it('clears the content field the chosen type does not use', function () {
        $group = QuestionGroup::factory()->readAndAnswer()->create();

        expect($group->reference_text)->not->toBeNull();

        // Switching to a plain quiz must not leave a passage behind that nothing
        // renders and nobody can see to delete.
        $this->actingAs($this->admin)
            ->put(route('admin.question-groups.update', $group), [
                'type' => 'quiz',
                'medium' => $group->medium->value,
                'name' => $group->name,
                'reference_text' => $group->reference_text,
                'order' => 0,
                'is_active' => true,
            ])
            ->assertRedirect(route('admin.question-groups.index'));

        expect($group->refresh()->reference_text)->toBeNull();
    });

    it('requires the passage or the video the chosen type depends on', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.question-groups.store'), [
                'type' => 'watch_and_answer',
                'medium' => 'ml',
                'name' => 'No link',
                'order' => 0,
            ])
            ->assertSessionHasErrors('video_url');
    });

    it('opens and closes a category to sign-ups without touching whether it is active', function () {
        $category = ExamCategory::query()->where('code', 'USS')->firstOrFail();

        expect($category->is_published)->toBeFalse();

        $this->actingAs($this->admin)
            ->put(route('admin.exam-categories.update', $category), [
                'code' => $category->code,
                'name' => ['ml' => 'യു.എസ്.എസ്', 'en' => 'USS'],
                'order' => $category->order,
                'is_active' => true,
                'is_published' => true,
            ])
            ->assertRedirect(route('admin.exam-categories.index'));

        expect($category->refresh()->is_published)->toBeTrue()
            ->and($category->is_active)->toBeTrue();
    });
});

describe('question management', function () {
    beforeEach(function () {
        $this->payload = [
            'medium' => 'ml',
            'grade_id' => Grade::query()->where('number', 4)->value('id'),
            'subject_id' => Subject::query()->where('code', 'MATHS')->value('id'),
            'type' => 'mcq',
            'difficulty' => 'easy',
            'status' => 'draft',
            'body' => 'രണ്ടും രണ്ടും എത്ര?',
            'explanation' => 'നാല്.',
            'options' => [
                ['body' => 'നാല്', 'is_correct' => '1', 'order' => 0],
                ['body' => 'മൂന്ന്', 'is_correct' => '0', 'order' => 1],
                ['body' => 'അഞ്ച്', 'is_correct' => '0', 'order' => 2],
                // The form always posts six rows; the blank ones must be ignored.
                ['body' => '', 'is_correct' => '0', 'order' => 3],
                ['body' => '', 'is_correct' => '0', 'order' => 4],
                ['body' => '', 'is_correct' => '0', 'order' => 5],
            ],
        ];
    });

    it('creates a question and drops the blank option rows', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.questions.store'), $this->payload)
            ->assertRedirect();

        $question = Question::query()->with('options')->latest('id')->firstOrFail();

        expect($question->body)->toBe('രണ്ടും രണ്ടും എത്ര?')
            ->and($question->options)->toHaveCount(3)
            ->and($question->correctOptions()->count())->toBe(1)
            ->and($question->status)->toBe(ContentStatus::Draft);
    });

    it('shows validation errors instead of a JSON envelope', function () {
        $response = $this->actingAs($this->admin)
            ->from(route('admin.questions.create'))
            ->post(route('admin.questions.store'), [...$this->payload, 'body' => '']);

        $response->assertRedirect(route('admin.questions.create'));
        $response->assertSessionHasErrors('body');
    });

    it('refuses a question with no correct option marked', function () {
        $options = $this->payload['options'];
        $options[0]['is_correct'] = '0';

        $this->actingAs($this->admin)
            ->from(route('admin.questions.create'))
            ->post(route('admin.questions.store'), [...$this->payload, 'options' => $options])
            ->assertSessionHasErrors('options');
    });

    it('turns comma separated blank answers into a list', function () {
        $this->actingAs($this->admin)->post(route('admin.questions.store'), [
            ...$this->payload,
            'type' => 'fill_blank',
            'options' => [],
            'payload' => ['blanks' => [['position' => 1, 'accepted' => '180, one hundred eighty']]],
        ])->assertRedirect();

        expect(Question::query()->latest('id')->first()->payload['blanks'][0]['accepted'])
            ->toBe(['180', 'one hundred eighty']);
    });

    it('bulk adds questions one after another, carrying where they belong and the last type', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.questions.bulk.store'), [...$this->payload, 'groups_shown' => '1'])
            ->assertRedirect(route('admin.questions.bulk'));

        // The next form arrives with the tagging and the type already chosen,
        // the question itself empty, and the first one listed below it.
        $this->actingAs($this->admin)
            ->get(route('admin.questions.bulk'))
            ->assertOk()
            ->assertSee('Question 2')
            ->assertSee('Added in this batch (1)')
            ->assertSee('രണ്ടും രണ്ടും എത്ര?')
            ->assertSessionHas('admin.questions.batch.shared.type', 'mcq')
            ->assertSessionHas('admin.questions.batch.shared.subject_id', $this->payload['subject_id']);

        $this->actingAs($this->admin)->post(route('admin.questions.bulk.store'), [
            ...$this->payload,
            'type' => 'true_false',
            'body' => 'Two is even.',
            'options' => [
                ['body' => 'True', 'is_correct' => '1', 'order' => 0],
                ['body' => 'False', 'is_correct' => '0', 'order' => 1],
            ],
        ])->assertRedirect(route('admin.questions.bulk'));

        $questions = Question::query()->latest('id')->take(2)->get();

        expect($questions)->toHaveCount(2)
            ->and($questions->pluck('subject_id')->unique()->all())->toBe([$this->payload['subject_id']])
            ->and($questions->first()->type->value)->toBe('true_false');

        $this->actingAs($this->admin)->get(route('admin.questions.bulk'))
            ->assertSee('Added in this batch (2)')
            ->assertSee('Question 3');

        // A new batch forgets the list.
        $this->actingAs($this->admin)->get(route('admin.questions.bulk', ['new' => 1]))
            ->assertSee('Question 1')
            ->assertDontSee('Added in this batch');
    });

    it('keeps a bulk question that fails validation on screen with its errors', function () {
        $this->actingAs($this->admin)
            ->from(route('admin.questions.bulk'))
            ->post(route('admin.questions.bulk.store'), [...$this->payload, 'body' => ''])
            ->assertRedirect(route('admin.questions.bulk'))
            ->assertSessionHasErrors('body');

        expect(Question::query()->count())->toBe(0);
    });

    it('publishes and unpublishes', function () {
        $question = Question::factory()->draft()->withOptions()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.questions.activate', $question))
            ->assertRedirect();

        expect($question->fresh())->status->toBe(ContentStatus::Active)
            ->approved_by->toBe($this->admin->id);

        $this->actingAs($this->admin)->post(route('admin.questions.deactivate', $question));

        expect($question->fresh()->status)->toBe(ContentStatus::Inactive);
    });

    it('archives rather than deletes', function () {
        $question = Question::factory()->withOptions()->create();

        $this->actingAs($this->admin)->delete(route('admin.questions.destroy', $question));

        expect($question->fresh()->status)->toBe(ContentStatus::Archived);
    });

    it('links two questions across mediums and refuses a same-medium link', function () {
        $ml = Question::factory()->medium(Medium::Malayalam)->withOptions()->create();
        $en = Question::factory()->medium(Medium::English)->withOptions()->create();
        $otherMl = Question::factory()->medium(Medium::Malayalam)->withOptions()->create();

        $this->actingAs($this->admin)
            ->post(route('admin.questions.link-translation', $ml), ['question_id' => $en->id]);

        expect($ml->fresh()->translation_group_id)
            ->not->toBeNull()
            ->toBe($en->fresh()->translation_group_id);

        $this->actingAs($this->admin)
            ->from(route('admin.questions.edit', $ml))
            ->post(route('admin.questions.link-translation', $ml), ['question_id' => $otherMl->id])
            ->assertSessionHasErrors('question_id');
    });
});

describe('exam categories', function () {
    it('saves the classes that define a category', function () {
        $grades = Grade::query()->whereIn('number', [9, 10])->pluck('id')->all();

        $this->actingAs($this->admin)->post(route('admin.exam-categories.store'), [
            'code' => 'STATE_TALENT',
            'name' => ['ml' => 'സ്റ്റേറ്റ്', 'en' => 'State Talent'],
            'order' => 0,
            'is_active' => '1',
            'grades' => $grades,
        ])->assertRedirect();

        $category = ExamCategory::query()->where('code', 'STATE_TALENT')->firstOrFail();

        expect($category->grades->pluck('number')->sort()->values()->all())->toBe([9, 10]);

        // And a class-9 student now lands on it, with no code change anywhere.
        expect(makeStudent(9)->examCategory->code)
            ->toBe('STATE_TALENT');
    });
});

describe('schools', function () {
    it('fills district and state in from the chosen sub district', function () {
        $subDistrict = SubDistrict::query()->with('district')->firstOrFail();

        $this->actingAs($this->admin)->post(route('admin.schools.store'), [
            'code' => '99001',
            'name_en' => 'Test HSS',
            'sub_district_id' => $subDistrict->id,
            'is_active' => '1',
        ])->assertRedirect();

        $school = School::query()->where('code', '99001')->firstOrFail();

        expect($school->district_id)->toBe($subDistrict->district_id)
            ->and($school->state_id)->toBe($subDistrict->district->state_id);
    });

    it('searches by name and by code', function () {
        School::factory()->create(['code' => '77001', 'name_en' => 'Aluva Higher Secondary']);
        School::factory()->create(['code' => '77002', 'name_en' => 'Kollam Model School']);

        $this->actingAs($this->admin)
            ->get(route('admin.schools.index', ['search' => 'Aluva']))
            ->assertOk()
            ->assertSee('Aluva Higher Secondary')
            ->assertDontSee('Kollam Model School');
    });
});

describe('badges', function () {
    it('builds the criteria JSON from the form fields', function () {
        $this->actingAs($this->admin)->post(route('admin.badges.store'), [
            'code' => 'FIFTY_RIGHT',
            'name' => ['ml' => 'അൻപത്', 'en' => 'Fifty Right'],
            'criteria_type' => 'total_correct',
            'criteria_value' => 50,
            'is_active' => '1',
        ])->assertRedirect();

        expect(Badge::query()->where('code', 'FIFTY_RIGHT')->first()->criteria)
            ->toBe(['type' => 'total_correct', 'value' => 50]);
    });
});

describe('students', function () {
    it('shows a student with their activity', function () {
        $student = makeStudent(4, ['name' => 'Meera']);

        $this->actingAs($this->admin)
            ->get(route('admin.users.show', $student))
            ->assertOk()
            ->assertSee('Meera');
    });

    it('suspends and restores an account', function () {
        $student = makeStudent(4);

        $this->actingAs($this->admin)
            ->patch(route('admin.users.status', $student), ['status' => 'suspended'])
            ->assertRedirect();

        expect($student->fresh()->status->value)->toBe('suspended');
    });
});

it('no longer exposes admin endpoints on the student API', function () {
    $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/questions')
        ->assertNotFound();
});

describe('subscriptions in the panel', function () {
    beforeEach(function () {
        $this->seed(PlanSeeder::class);

        $this->family = makeStudent(4)->account;
        $this->family->forceFill(['name' => 'Reshma Nair', 'email' => 'reshma@example.com'])->save();
    });

    it('lists accounts with their plan and child count', function () {
        $response = $this->actingAs($this->admin)->get(route('admin.subscriptions.index'));

        $response->assertOk()->assertSee('Reshma Nair')->assertSee('Free trial');
    });

    it('searches by email', function () {
        makeStudent(4)->account->forceFill(['name' => 'Someone Else', 'email' => 'other@example.com'])->save();

        $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.index', ['search' => 'reshma@example.com']))
            ->assertOk()
            ->assertSee('Reshma Nair')
            ->assertDontSee('Someone Else');
    });

    it('grants a paid plan to one child, and records who did it and why', function () {
        $family = Plan::query()->where('code', 'FAMILY')->firstOrFail();

        $this->actingAs($this->admin)
            ->patch(route('admin.subscriptions.update', $this->family), [
                'student_id' => $this->family->defaultStudent()->id,
                'plan_id' => $family->id,
                'status' => 'active',
                'ends_at' => now()->addYear()->toDateString(),
                'reason' => 'Paid by bank transfer, ref 4471',
            ])
            ->assertRedirect();

        $subscription = subscriptionOf($this->family);

        expect($subscription->status->value)->toBe('active')
            ->and($subscription->student_id)->toBe($this->family->defaultStudent()->id)
            ->and($subscription->isEntitled())->toBeTrue();

        $event = $subscription->events()->first();

        // A record of what changed but not who or why is half an answer.
        expect($event->reason)->toBe('Paid by bank transfer, ref 4471')
            ->and($event->performed_by)->toBe($this->admin->id)
            ->and($event->actorName())->toBe($this->admin->name);
    });

    it('clears the plan when an administrator chooses "No plan"', function () {
        $family = Plan::query()->where('code', 'FAMILY')->firstOrFail();
        $price = $family->prices()->first();

        $this->actingAs($this->admin)->patch(route('admin.subscriptions.update', $this->family), [
            'student_id' => $this->family->defaultStudent()->id,
            'plan_id' => $family->id,
            'plan_price_id' => $price?->id,
            'status' => 'active',
            'extra_students' => 0,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Paid up front',
        ])->assertSessionHasNoErrors();

        // The form sends every field every time, so "No plan" arrives as an
        // empty string. It used to be read as "unchanged" and quietly ignored.
        $this->actingAs($this->admin)->patch(route('admin.subscriptions.update', $this->family), [
            'student_id' => $this->family->defaultStudent()->id,
            'plan_id' => '',
            'plan_price_id' => '',
            'status' => 'active',
            'extra_students' => 0,
            'ends_at' => now()->addYear()->toDateString(),
            'reason' => 'Moved off the plan, goodwill access',
        ])->assertSessionHasNoErrors();

        $subscription = subscriptionOf($this->family);

        // And the price goes with it: every price belongs to a plan.
        expect($subscription->plan_id)->toBeNull()
            ->and($subscription->plan_price_id)->toBeNull();
    });

    it('preselects Active when opening an ended subscription, so extending it gives access', function () {
        subscriptionOf($this->family)->update([
            'status' => 'expired',
            'ends_at' => now()->subDays(3),
        ]);

        $html = $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.show', $this->family))
            ->assertOk()
            ->getContent();

        expect($html)->toMatch('/<option value="active"\s+selected/');
    });

    it('refuses an expired status with a future end date', function () {
        $this->actingAs($this->admin)->patch(route('admin.subscriptions.update', $this->family), [
            'student_id' => $this->family->defaultStudent()->id,
            'status' => 'expired',
            'ends_at' => now()->addMonth()->toDateString(),
            'reason' => 'Extending by hand',
        ])->assertSessionHasErrors('status');

        expect(subscriptionOf($this->family)->ends_at->isFuture())->toBeTrue()
            ->and(subscriptionOf($this->family)->status->value)->toBe('trialing');
    });

    it('lists a trial past its end date as expired before the nightly sweep runs', function () {
        subscriptionOf($this->family)->update(['ends_at' => now()->subDay()]);

        $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.index', ['status' => 'expired']))
            ->assertOk()
            ->assertSee('Reshma Nair');

        $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.index', ['status' => 'trialing']))
            ->assertOk()
            ->assertDontSee('Reshma Nair');
    });

    it('offers a date on the form for a child with no subscription', function () {
        $account = User::factory()->create();
        $account->assignRole('student');
        Student::factory()->forAccount($account)->inGrade(4)->create();

        // Required and empty is a form that cannot be submitted as drawn, which
        // is what "Add a subscription" used to be.
        $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.show', $account))
            ->assertOk()
            ->assertSee('value="'.now()->addYear()->toDateString().'"', false);
    });

    it('refuses a grant with no reason', function () {
        $this->actingAs($this->admin)
            ->patch(route('admin.subscriptions.update', $this->family), [
                'status' => 'active',
                'extra_students' => 0,
                'ends_at' => now()->addYear()->toDateString(),
            ])
            ->assertSessionHasErrors('reason');
    });

    it('shows the history, starting with the trial', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.subscriptions.show', $this->family))
            ->assertOk()
            ->assertSee('Trial started')
            ->assertSee('System');
    });

    it('lets an admin add a plan and a price', function () {
        $this->actingAs($this->admin)->post(route('admin.plans.store'), [
            'code' => 'SCHOOL',
            'name' => ['ml' => 'സ്കൂൾ', 'en' => 'School'],
            'included_students' => 5,
            'trial_days' => 0,
            'order' => 3,
            'is_active' => 1,
        ])->assertRedirect();

        $plan = Plan::query()->where('code', 'SCHOOL')->firstOrFail();

        AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);

        // Rupees in the form, paise in the database.
        $this->actingAs($this->admin)->post(route('admin.plan-prices.store'), [
            'plan_id' => $plan->id,
            'period' => 'monthly',
            'amount_rupees' => '499.50',
            'extra_student_rupees' => '99',
            'is_active' => 1,
        ])->assertRedirect();

        // Extra children are retired: each child carries their own plan.
        expect($plan->prices()->first()->amount)->toBe(49950);
    });

    it('keeps exactly one default plan', function () {
        $this->actingAs($this->admin)->post(route('admin.plans.store'), [
            'code' => 'NEWDEFAULT',
            'name' => ['ml' => 'പുതിയ', 'en' => 'New'],
            'included_students' => 2,
            'is_default' => 1,
            'is_active' => 1,
        ])->assertRedirect();

        // A second default would make "which plan does a new account get?"
        // ambiguous, and StartTrial would pick arbitrarily.
        expect(Plan::query()->where('is_default', true)->count())->toBe(1)
            ->and(Plan::default()->code)->toBe('NEWDEFAULT');
    });

    it('saves the features ticked for a plan, and clears them when none are', function () {
        $payload = [
            'code' => 'BASIC',
            'name' => ['ml' => 'ബേസിക്', 'en' => 'Basic'],
            'included_students' => 2,
            'is_active' => 1,
            'features' => ['random_quiz', 'timed_quiz'],
        ];

        $this->actingAs($this->admin)->post(route('admin.plans.store'), $payload)->assertRedirect();

        $plan = Plan::query()->where('code', 'BASIC')->firstOrFail();

        expect($plan->features)->toBe(['random_quiz', 'timed_quiz']);

        // Unticking every box posts no `features` key at all.
        unset($payload['features']);
        $this->actingAs($this->admin)->put(route('admin.plans.update', $plan), $payload)->assertRedirect();

        expect($plan->fresh()->features)->toBe([]);
    });

    it('offers features to tick on the FREE plan only, as every other plan opens everything', function () {
        $this->actingAs($this->admin)->get(route('admin.plans.create'))
            ->assertOk()
            ->assertSee('opens everything')
            ->assertDontSee('name="features[]"', false);

        $free = Plan::free() ?? Plan::query()->create([
            'code' => config('quiz.subscription.free_plan_code'),
            'name' => ['ml' => 'സൗജന്യം', 'en' => 'Free'],
            'included_students' => 1,
        ]);

        $this->actingAs($this->admin)->get(route('admin.plans.edit', $free))
            ->assertOk()
            ->assertSee('name="features[]"', false);
    });

    it('opens the edit form with the plan\'s saved name and description filled in', function () {
        $plan = Plan::query()->create([
            'code' => 'SCHOOL',
            'name' => ['ml' => 'സ്കൂൾ', 'en' => 'School plan'],
            'description' => ['ml' => 'ഒരു വർഷം', 'en' => 'One school year'],
            'included_students' => 1,
            'features' => ['random_quiz'],
        ]);

        // The fields used to open blank, so saving an unchanged plan failed
        // ("name.ml is required") and retyping only the name wiped the description.
        $this->actingAs($this->admin)
            ->get(route('admin.plans.edit', $plan))
            ->assertOk()
            ->assertSee('value="സ്കൂൾ"', false)
            ->assertSee('value="School plan"', false)
            ->assertSee('value="One school year"', false);
    });

    it('refuses a feature code that does not exist', function () {
        $this->actingAs($this->admin)->post(route('admin.plans.store'), [
            'code' => 'BAD',
            'name' => ['ml' => 'ബാഡ്', 'en' => 'Bad'],
            'included_students' => 2,
            'features' => ['teleport'],
        ])->assertSessionHasErrors('features.0');
    });
});

describe('deleting plans and prices', function () {
    beforeEach(function () {
        $this->seed(PlanSeeder::class);
        $this->family = Plan::query()->where('code', 'FAMILY')->firstOrFail();
    });

    it('refuses to delete the FREE plan and the default plan', function () {
        foreach (['FREE', 'TRIAL'] as $code) {
            $plan = Plan::query()->where('code', $code)->firstOrFail();

            $this->actingAs($this->admin)->delete(route('admin.plans.destroy', $plan))
                ->assertSessionHasErrors('delete');

            expect($plan->fresh())->not->toBeNull();
        }
    });

    it('refuses to delete a plan families are on', function () {
        subscriptionOf(makeStudent(4))->update(['plan_id' => $this->family->id]);

        $this->actingAs($this->admin)->delete(route('admin.plans.destroy', $this->family))
            ->assertSessionHasErrors('delete');

        expect($this->family->fresh())->not->toBeNull()
            ->and($this->family->prices()->count())->toBeGreaterThan(0);
    });

    it('refuses to delete a price somebody has paid at', function () {
        $price = $this->family->prices()->firstOrFail();
        $account = makeStudent(4)->account;

        Payment::query()->create([
            'user_id' => $account->id,
            'gateway' => 'fake',
            'gateway_order_id' => 'order_test_1',
            'amount' => $price->amount,
            'currency' => 'INR',
            'status' => 'created',
            'plan_price_id' => $price->id,
            'extra_students' => 0,
        ]);

        $this->actingAs($this->admin)->delete(route('admin.plan-prices.destroy', $price))
            ->assertSessionHasErrors('delete');

        expect($price->fresh())->not->toBeNull();
    });

    it('still deletes a plan and a price nothing depends on', function () {
        $plan = Plan::query()->create([
            'code' => 'SPARE',
            'name' => ['ml' => 'സ്പെയർ', 'en' => 'Spare'],
            'included_students' => 1,
            'features' => [],
        ]);
        $price = $this->family->prices()->firstOrFail();
        $price->update(['plan_id' => $plan->id]);

        $this->actingAs($this->admin)->delete(route('admin.plan-prices.destroy', $price))
            ->assertSessionHasNoErrors();
        $this->actingAs($this->admin)->delete(route('admin.plans.destroy', $plan))
            ->assertSessionHasNoErrors();

        expect($plan->fresh())->toBeNull()->and($price->fresh())->toBeNull();
    });
});

describe('offer pricing in the panel', function () {
    beforeEach(function () {
        AppSettings::set(AppSettings::EXTRA_STUDENTS_ENABLED, true);

        $this->seed(PlanSeeder::class);

        // A plan of its own: FAMILY already has a price for every cycle, and one
        // price per plan per cycle is enforced - so creating another would be
        // rejected and the assertion would read the seeded row instead.
        $this->plan = Plan::query()->create([
            'code' => 'TESTPLAN',
            'name' => ['ml' => 'ടെസ്റ്റ്', 'en' => 'Test'],
            'included_students' => 2,
            'is_active' => true,
        ]);
    });

    it('stores a base price typed in rupees as paise', function () {
        $this->actingAs($this->admin)->post(route('admin.plan-prices.store'), [
            'plan_id' => $this->plan->id,
            'period' => 'monthly',
            'amount_rupees' => '149',
            'base_amount_rupees' => '299',
            'extra_student_rupees' => '79',
            'base_extra_student_rupees' => '149',
            'is_active' => 1,
        ])->assertRedirect();

        $price = $this->plan->prices()->where('period', 'monthly')->firstOrFail();

        expect($price->amount)->toBe(14900)
            ->and($price->base_amount)->toBe(29900)
            ->and($price->discountPercent())->toBe(50);
    });

    it('refuses a base price that is not higher than the price', function () {
        // A "discount" from 199 to 199 is not a discount.
        $this->actingAs($this->admin)->post(route('admin.plan-prices.store'), [
            'plan_id' => $this->plan->id,
            'period' => 'monthly',
            'amount_rupees' => '199',
            'base_amount_rupees' => '199',
            'extra_student_rupees' => '99',
            'is_active' => 1,
        ])->assertSessionHasErrors('base_amount_rupees');
    });

    it('leaves the base price null when the field is blank', function () {
        $this->actingAs($this->admin)->post(route('admin.plan-prices.store'), [
            'plan_id' => $this->plan->id,
            'period' => 'monthly',
            'amount_rupees' => '199',
            'base_amount_rupees' => '',
            'extra_student_rupees' => '99',
            'is_active' => 1,
        ])->assertRedirect();

        expect($this->plan->prices()->where('period', 'monthly')->value('base_amount'))->toBeNull();
    });
});

describe('importing questions from a spreadsheet', function () {
    beforeEach(function () {
        $this->editor = User::factory()->create();
        $this->editor->assignRole('content_editor');
    });

    /** A CSV built in the test - the reader picks its parser from the extension. */
    function importCsv(string $rows): TestResponse
    {
        $header = 'medium,class,subject,type,difficulty,question,explanation,'
            .'option_1,option_2,option_3,option_4,correct,blanks,exam,year,status';

        return test()->post(route('admin.questions.import.store'), [
            'file' => UploadedFile::fake()->createWithContent(
                'questions.csv',
                $header."\n".$rows,
            ),
        ]);
    }

    it('serves the template as a spreadsheet', function () {
        $this->actingAs($this->admin)
            ->get(route('admin.questions.import.template'))
            ->assertOk()
            ->assertDownload('question-import-template.xlsx');
    });

    it('imports a valid sheet as draft questions with their options', function () {
        $this->actingAs($this->admin);

        importCsv('ml,4,MATHS,mcq,easy,"12 + 8 = ?","ഇരുപത്",20,18,22,16,1,,LSS,2023,')
            ->assertRedirect(route('admin.questions.import.form'))
            ->assertSessionHas('import_summary', '1 created, 0 updated, 0 skipped.');

        $question = Question::query()->where('body', '12 + 8 = ?')->firstOrFail();

        expect($question->status->value)->toBe('draft')
            ->and($question->options)->toHaveCount(4)
            ->and($question->options->firstWhere('is_correct', true)->body)->toBe('20');
    });

    it('reports a bad row by line number and keeps the good ones', function () {
        $this->actingAs($this->admin);

        importCsv(
            'ml,4,MATHS,mcq,easy,"Good question?",,A,B,C,D,1,,,,'."\n"
            .'ml,4,NOSUCHSUBJECT,mcq,easy,"Bad question?",,A,B,C,D,1,,,,'
        )->assertSessionHas('import_summary', '1 created, 0 updated, 1 skipped.');

        // Row 3: header is row 1, the bad row is the second data row.
        expect(session('import_errors'))->toHaveKey(3)
            ->and(Question::query()->where('body', 'Good question?')->exists())->toBeTrue()
            ->and(Question::query()->where('body', 'Bad question?')->exists())->toBeFalse();
    });

    it('never lets a sheet publish - a status column is ignored', function () {
        // An editor cannot publish through the form; a spreadsheet must not be
        // the back door. Even an admin's sheet lands as drafts.
        $this->actingAs($this->admin);

        importCsv('ml,4,MATHS,mcq,easy,"Sneaky question?",,A,B,C,D,1,,,,active');

        expect(Question::query()->where('body', 'Sneaky question?')->firstOrFail()->status->value)
            ->toBe('draft');
    });

    it('lets a content editor import', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.form'))
            ->assertOk()
            ->assertSee('Download template');

        $this->actingAs($this->editor);
        importCsv('en,5,EVS,true_false,easy,"The Sun rises in the east.",,True,False,,,1,,,,')
            ->assertSessionHas('import_summary', '1 created, 0 updated, 0 skipped.');
    });

    it('rejects a file that is not a spreadsheet', function () {
        $this->actingAs($this->admin)
            ->post(route('admin.questions.import.store'), [
                'file' => UploadedFile::fake()->create('notes.pdf', 100, 'application/pdf'),
            ])
            ->assertSessionHasErrors('file');
    });
});

describe('pinning a question to a level', function () {
    it('saves the chosen level and clears it again', function () {
        $this->seed(GamificationSeeder::class);

        $level = Level::query()->where('level_number', 3)->firstOrFail();
        $question = Question::factory()->withOptions()->create();

        $payload = fn (?int $levelId): array => [
            'medium' => $question->medium->value,
            'subject_id' => $question->subject_id,
            'type' => 'mcq',
            'difficulty' => 'easy',
            'status' => 'draft',
            'body' => $question->body,
            'level_id' => $levelId,
            'options' => $question->options->map(fn ($o, $i) => [
                'body' => $o->body, 'is_correct' => $o->is_correct ? '1' : '0', 'order' => $i,
            ])->all(),
        ];

        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), $payload($level->id))
            ->assertRedirect();

        expect($question->refresh()->level_id)->toBe($level->id);

        // "— Any level —" posts empty, and that has to actually unpin it.
        $this->actingAs($this->admin)
            ->put(route('admin.questions.update', $question), $payload(null))
            ->assertRedirect();

        expect($question->refresh()->level_id)->toBeNull();
    });

    it('offers the level dropdown on the question form', function () {
        $this->seed(GamificationSeeder::class);

        $this->actingAs($this->admin)
            ->get(route('admin.questions.create'))
            ->assertOk()
            ->assertSee('Level')
            ->assertSee('— Any level —');
    });
});

describe('publishing in bulk', function () {
    it('publishes and unpublishes many questions in one request', function () {
        $questions = Question::factory()->count(3)->create(['status' => ContentStatus::Draft]);

        $response = $this->actingAs($this->admin)
            ->postJson(route('admin.questions.status'), [
                'ids' => $questions->pluck('id')->all(),
                'status' => 'active',
            ]);

        $response->assertOk()
            ->assertJson(['status' => 'active', 'refused' => 0]);

        expect($response->json('updated'))->toHaveCount(3)
            ->and(Question::query()->where('status', ContentStatus::Active)->count())->toBe(3)
            // The audit trail must not depend on which button was used.
            ->and(Question::query()->whereNull('approved_at')->count())->toBe(0);

        $this->actingAs($this->admin)
            ->postJson(route('admin.questions.status'), [
                'ids' => $questions->pluck('id')->all(),
                'status' => 'inactive',
            ])
            ->assertOk();

        expect(Question::query()->where('status', ContentStatus::Inactive)->count())->toBe(3);
    });

    it('refuses a content editor, and says how many it refused', function () {
        // Writing a question and deciding thousands of students should see it are
        // different decisions - the bulk bar must not be a way round that.
        $editor = User::factory()->create(['password' => 'secret123']);
        $editor->assignRole('content_editor');

        $questions = Question::factory()->count(2)->create(['status' => ContentStatus::Draft]);

        $response = $this->actingAs($editor)
            ->postJson(route('admin.questions.status'), [
                'ids' => $questions->pluck('id')->all(),
                'status' => 'active',
            ]);

        $response->assertOk()->assertJson(['refused' => 2]);

        expect($response->json('updated'))->toBe([])
            ->and(Question::query()->where('status', ContentStatus::Active)->count())->toBe(0);
    });

    it('accepts only publish and unpublish, never archive', function () {
        $question = Question::factory()->create();

        $this->actingAs($this->admin)
            ->postJson(route('admin.questions.status'), [
                'ids' => [$question->id],
                'status' => 'archived',
            ])
            ->assertStatus(422);

        $this->actingAs($this->admin)
            ->postJson(route('admin.questions.status'), ['ids' => [], 'status' => 'active'])
            ->assertStatus(422);
    });

    it('puts the checkboxes and the bulk bar on the listing', function () {
        Question::factory()->create();

        $this->actingAs($this->admin)
            ->get(route('admin.questions.index'))
            ->assertOk()
            ->assertSee('data-pick', false)
            ->assertSee('id="bulk-bar"', false)
            ->assertSee('data-status-form', false);
    });
});

describe('how many rows the bank shows', function () {
    it('shows 25 by default and honours a chosen count', function () {
        Question::factory()->count(60)->create();

        $default = $this->actingAs($this->admin)->get(route('admin.questions.index'));
        expect(substr_count($default->getContent(), 'data-pick='))->toBe(25);

        $fifty = $this->actingAs($this->admin)->get(route('admin.questions.index', ['per_page' => 50]));
        expect(substr_count($fifty->getContent(), 'data-pick='))->toBe(50);
    });

    it('ignores a row count it does not offer', function () {
        // A URL is not trusted input just because only staff have the link -
        // ?per_page=100000 would render the whole bank into one page of HTML.
        Question::factory()->count(30)->create();

        $response = $this->actingAs($this->admin)
            ->get(route('admin.questions.index', ['per_page' => 100000]));

        $response->assertOk();
        expect(substr_count($response->getContent(), 'data-pick='))->toBe(25);
    });

    it('keeps the row count while paging and filtering', function () {
        Question::factory()->count(60)->medium(Medium::English)->create();

        $response = $this->actingAs($this->admin)
            ->get(route('admin.questions.index', ['per_page' => 50, 'medium' => 'en']));

        $response->assertOk()
            // withQueryString() has to carry both onto the page links, or page 2
            // silently drops back to 25 rows of every medium.
            ->assertSee('per_page=50', false)
            ->assertSee('medium=en', false);
    });
});
