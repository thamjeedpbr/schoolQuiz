<?php

declare(strict_types=1);

use App\Actions\StartTrial;
use App\Models\Grade;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    // One account is one student today (`max_students` = 1). Families that already
    // have more keep them, so everything here still holds; adding needs the cap off.
    config(['quiz.subscription.max_students' => null]);

    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    // One parent, two children in different classes.
    $this->parent = User::factory()->create(['email' => 'parent@example.com']);
    $this->parent->assignRole('student');

    $this->elder = Student::factory()->forAccount($this->parent)->inGrade(7)
        ->create(['name' => 'Anjali', 'is_default' => true]);
    $this->younger = Student::factory()->forAccount($this->parent)->inGrade(3)
        ->create(['name' => 'Kiran']);

    // Every real account has a subscription; one built by hand needs the same,
    // or it reads as lapsed and gets the five-answer daily cap.
    app(StartTrial::class)($this->parent);
});

it('lists every child on the account with their progress', function () {
    $response = actingAsStudent($this->elder)->getJson('/api/v1/students');

    $response->assertOk();

    expect($response->json('data'))->toHaveCount(2)
        // Default first, so the app knows which to open.
        ->and($response->json('data.0.name'))->toBe('Anjali')
        ->and($response->json('data.0.is_default'))->toBeTrue()
        ->and($response->json('data.1.name'))->toBe('Kiran')
        ->and($response->json('data.0.progress'))->toHaveKeys(['points_total', 'level', 'streak_current']);
});

it('adds another child to the account', function () {
    // Two children fill the included slots, so a third needs one bought. The
    // limit itself is covered in SubscriptionTest; this is about what happens
    // once there is room.
    subscriptionOf($this->parent)->forceFill(['extra_students' => 1])->save();

    $response = actingAsStudent($this->elder)->postJson('/api/v1/students', [
        'name' => 'Devika',
        'grade_id' => Grade::query()->where('number', 5)->value('id'),
    ]);

    $response->assertCreated();

    expect($this->parent->students()->count())->toBe(3)
        // Class 5 puts the new child on the USS board, worked out automatically.
        ->and($response->json('data.exam_category.code'))->toBe('USS')
        ->and($response->json('data.is_default'))->toBeFalse();
});

it('gives each child their own class, medium and exam board', function () {
    expect($this->elder->examCategory->code)->toBe('USS')
        ->and($this->younger->examCategory->code)->toBe('LSS');

    $this->younger->update(['medium_preference' => 'en']);

    // Each child keeps their own medium - which decides their QUESTIONS - while
    // the interface stays put. A parent switching child should not watch every
    // label in the app change language around them.
    expect($this->elder->medium_preference->value)->toBe('ml')
        ->and($this->younger->fresh()->medium_preference->value)->toBe('en');

    questionIn('MATHS', 3);
    questionIn('BASIC_SCIENCE', 5);

    // Compared on one exam category: subjects never cross categories, so a USS
    // child and an LSS child would share none to compare.
    onExamCategory($this->elder, 'LSS');

    $elderSubjects = actingAsStudent($this->elder)->getJson('/api/v1/catalog/subjects');
    $youngerSubjects = actingAsStudent($this->younger->fresh())->getJson('/api/v1/catalog/subjects');

    $nameOf = fn ($r, string $code) => collect($r->json('data'))->firstWhere('code', $code)['name'];

    expect($nameOf($elderSubjects, 'MATHS'))->toBe($nameOf($youngerSubjects, 'MATHS'));

    // And a different subject list: Basic Science starts at class 5.
    expect(collect($elderSubjects->json('data'))->pluck('code'))->toContain('BASIC_SCIENCE');
    expect(collect($youngerSubjects->json('data'))->pluck('code'))->not->toContain('BASIC_SCIENCE');
});

it('keeps each child answers separate', function () {
    Question::factory()->count(4)->inGrade(3)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    // The younger child answers one question.
    $served = actingAsStudent($this->younger)->getJson('/api/v1/feed/next');
    $question = Question::query()->with('options')->findOrFail($served->json('data.0.id'));

    actingAsStudent($this->younger)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
    ])->assertOk();

    expect(QuestionResponse::query()->where('student_id', $this->younger->id)->count())->toBe(1)
        ->and(QuestionResponse::query()->where('student_id', $this->elder->id)->count())->toBe(0);

    // Points landed on the child who answered, not the account or the sibling.
    expect($this->younger->fresh()->total_answered)->toBe(1)
        ->and($this->elder->fresh()->total_answered)->toBe(0);
});

it('serves the same question again to a sibling who has not seen it', function () {
    $question = Question::factory()->inGrade(3)->subject('MATHS')->withOptions(4, correctIndex: 0)->create();

    actingAsStudent($this->younger)->getJson('/api/v1/feed/next');
    actingAsStudent($this->younger)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
    ])->assertOk();

    // Retired for Kiran. Anjali is in class 7 and on the same exam category, so
    // class-3 questions are still eligible for her - one child's history must
    // not shrink another's pool.
    onExamCategory($this->elder, 'LSS');

    $forElder = actingAsStudent($this->elder)->getJson('/api/v1/feed/next');

    expect($forElder->json('data.0.id'))->toBe($question->id);
});

it('switches child by issuing a token bound to them', function () {
    $response = actingAsStudent($this->elder)
        ->postJson("/api/v1/students/{$this->younger->id}/token");

    $response->assertOk();
    expect($response->json('data.student.name'))->toBe('Kiran');

    // That token now acts as Kiran, whatever the previous one was doing.
    $this->app['auth']->forgetGuards();

    $me = $this->withHeader('Authorization', 'Bearer '.$response->json('data.token'))
        ->getJson('/api/v1/me/progress');

    $me->assertOk();
});

it('refuses a token for a child on someone else account', function () {
    $stranger = makeStudent(4);

    $response = actingAsStudent($this->elder)
        ->postJson("/api/v1/students/{$stranger->id}/token");

    $response->assertForbidden();
});

it('refuses to read another account child', function () {
    $stranger = makeStudent(4);

    actingAsStudent($this->elder)
        ->getJson("/api/v1/students/{$stranger->id}")
        ->assertForbidden();
});

it('changes which child the app opens on', function () {
    actingAsStudent($this->elder)
        ->postJson("/api/v1/students/{$this->younger->id}/default")
        ->assertOk();

    expect($this->younger->fresh()->is_default)->toBeTrue()
        // Exactly one default per account.
        ->and($this->elder->fresh()->is_default)->toBeFalse();
});

it('removes a child but never the last one', function () {
    actingAsStudent($this->elder)
        ->deleteJson("/api/v1/students/{$this->younger->id}")
        ->assertOk();

    expect($this->parent->students()->count())->toBe(1);

    $response = actingAsStudent($this->elder->fresh())
        ->deleteJson("/api/v1/students/{$this->elder->id}");

    expect($response)->toBeErrorEnvelope('LAST_STUDENT');
    expect($this->parent->students()->count())->toBe(1);
});

it('hands the default on when the default child is removed', function () {
    actingAsStudent($this->elder)
        ->deleteJson("/api/v1/students/{$this->elder->id}")
        ->assertOk();

    expect($this->younger->fresh()->is_default)->toBeTrue();
});

it('gives each child their own streak and daily reward', function () {
    actingAsStudent($this->elder)->postJson('/api/v1/rewards/daily/claim')->assertOk();

    // The sibling has not claimed, so theirs is still waiting.
    $response = actingAsStudent($this->younger)->getJson('/api/v1/rewards');

    expect($response->json('data.available'))->toBeTrue();

    expect($this->elder->fresh()->coins)->toBeGreaterThan(0)
        ->and($this->younger->fresh()->coins)->toBe(0);
});
