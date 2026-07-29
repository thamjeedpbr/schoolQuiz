<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->grade = Grade::query()->where('number', 4)->value('id');
    $this->subject = Subject::query()->where('code', 'MATHS')->value('id');
});

/** @param array<string, mixed> $overrides */
function mcqPayload(array $overrides = []): array
{
    return array_merge([
        'medium' => 'ml',
        'grade_id' => test()->grade,
        'subject_id' => test()->subject,
        'type' => 'mcq',
        'difficulty' => 'easy',
        'body' => 'രണ്ടും രണ്ടും എത്ര?',
        'explanation' => 'രണ്ടും രണ്ടും നാല്.',
        'options' => [
            ['body' => 'നാല്', 'is_correct' => true],
            ['body' => 'മൂന്ന്', 'is_correct' => false],
            ['body' => 'അഞ്ച്', 'is_correct' => false],
            ['body' => 'ആറ്', 'is_correct' => false],
        ],
    ], $overrides);
}

it('creates a question with four options and one marked correct', function () {
    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/questions', mcqPayload());

    $response->assertCreated();
    expect($response)->toBeSuccessEnvelope();

    $question = Question::query()->with('options')->latest('id')->first();

    expect($question->medium->value)->toBe('ml')
        ->and($question->body)->toBe('രണ്ടും രണ്ടും എത്ര?')
        ->and($question->explanation)->toBe('രണ്ടും രണ്ടും നാല്.')
        ->and($question->options)->toHaveCount(4)
        ->and($question->correctOptions()->count())->toBe(1)
        ->and($question->correctOptions()->first()->body)->toBe('നാല്')
        // New questions start as drafts - they are not served until published.
        ->and($question->status)->toBe(ContentStatus::Draft);
});

it('allows two to six options rather than a fixed four', function (int $count) {
    $options = [];
    for ($i = 0; $i < $count; $i++) {
        $options[] = ['body' => "option {$i}", 'is_correct' => $i === 0];
    }

    $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/questions', mcqPayload(['options' => $options]))
        ->assertCreated();
})->with([2, 3, 4, 5, 6]);

it('rejects more options than allowed', function () {
    $options = [];
    for ($i = 0; $i < 7; $i++) {
        $options[] = ['body' => "option {$i}", 'is_correct' => $i === 0];
    }

    $response = $this->actingAs($this->admin)
        ->postJson('/api/v1/admin/questions', mcqPayload(['options' => $options]));

    $response->assertStatus(422);
    expect($response->json('errors.options'))->not->toBeEmpty();
});

it('refuses a question with no correct option', function () {
    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'options' => [
            ['body' => 'a', 'is_correct' => false],
            ['body' => 'b', 'is_correct' => false],
        ],
    ]));

    $response->assertStatus(422);
    expect($response->json('errors.options.0'))->toContain('correct answer');
});

it('supports more than one correct option', function () {
    $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'options' => [
            ['body' => 'a', 'is_correct' => true],
            ['body' => 'b', 'is_correct' => true],
            ['body' => 'c', 'is_correct' => false],
            ['body' => 'd', 'is_correct' => false],
        ],
    ]))->assertCreated();

    expect(Question::query()->latest('id')->first()->correctOptions()->count())->toBe(2);
});

it('requires true/false to have exactly two options and one answer', function () {
    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'type' => 'true_false',
        'options' => [
            ['body' => 'ശരി', 'is_correct' => true],
            ['body' => 'തെറ്റ്', 'is_correct' => false],
            ['body' => 'ഒന്നുമല്ല', 'is_correct' => false],
        ],
    ]));

    $response->assertStatus(422);
    expect($response->json('errors.options.0'))->toContain('exactly two options');
});

it('validates match pairs live in the payload', function () {
    $valid = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'type' => 'match',
        'options' => null,
        'payload' => ['pairs' => [
            ['left' => 'ഹൃദയം', 'right' => 'രക്തം'],
            ['left' => 'ശ്വാസകോശം', 'right' => 'വായു'],
        ]],
    ]));

    $valid->assertCreated();

    $invalid = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'type' => 'match',
        'options' => null,
        'payload' => ['pairs' => [['left' => 'ഹൃദയം', 'right' => '']]],
    ]));

    $invalid->assertStatus(422);
});

it('validates fill-in-the-blank accepted answers', function () {
    $invalid = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions', mcqPayload([
        'type' => 'fill_blank',
        'options' => null,
        'payload' => ['blanks' => [['position' => 1, 'accepted' => []]]],
    ]));

    $invalid->assertStatus(422);
    expect($invalid->json('errors.payload.0'))->toContain('accepted answer');
});

it('publishes a question so the feed can serve it', function () {
    $question = Question::factory()->draft()->withOptions()->create();

    $response = $this->actingAs($this->admin)
        ->postJson("/api/v1/admin/questions/{$question->id}/activate");

    $response->assertOk();

    $question->refresh();

    expect($question->status)->toBe(ContentStatus::Active)
        ->and($question->approved_by)->toBe($this->admin->id)
        ->and($question->approved_at)->not->toBeNull();
});

it('replaces the whole option set on update, never merges', function () {
    $question = Question::factory()->withOptions(4)->create();

    $this->actingAs($this->admin)->putJson("/api/v1/admin/questions/{$question->id}", [
        'options' => [
            ['body' => 'new a', 'is_correct' => true],
            ['body' => 'new b', 'is_correct' => false],
        ],
    ])->assertOk();

    $options = $question->fresh('options')->options;

    expect($options)->toHaveCount(2)
        ->and($options->pluck('body')->all())->toBe(['new a', 'new b']);
});

it('archives rather than deletes, so past answers and stats survive', function () {
    $question = Question::factory()->withOptions()->create();

    $this->actingAs($this->admin)
        ->deleteJson("/api/v1/admin/questions/{$question->id}")
        ->assertOk();

    expect($question->fresh()->status)->toBe(ContentStatus::Archived);
});

it('bulk publishes a batch of imported questions', function () {
    $ids = Question::factory()->count(5)->draft()->create()->pluck('id')->all();

    $response = $this->actingAs($this->admin)->postJson('/api/v1/admin/questions-bulk-status', [
        'ids' => $ids,
        'status' => 'active',
    ]);

    $response->assertOk();
    expect($response->json('data.updated'))->toBe(5);
    expect(Question::query()->whereIn('id', $ids)->where('status', 'active')->count())->toBe(5);
});

it('filters the list by medium, class, subject and status', function () {
    Question::factory()->medium(App\Enums\Medium::Malayalam)->inGrade(4)->subject('MATHS')->create();
    Question::factory()->medium(App\Enums\Medium::English)->inGrade(4)->subject('MATHS')->create();
    Question::factory()->medium(App\Enums\Medium::English)->inGrade(7)->subject('ENGLISH')->create();

    $response = $this->actingAs($this->admin)
        ->getJson('/api/v1/admin/questions?medium=en&subject_id='.$this->subject);

    expect($response)->toBePaginatedEnvelope();
    expect($response->json('data'))->toHaveCount(1);
    expect($response->json('data.0.medium'))->toBe('en');
});

it('keeps students out of the admin question API', function () {
    $student = User::factory()->student()->inGrade(4)->create();

    $this->actingAs($student)
        ->getJson('/api/v1/admin/questions')
        ->assertForbidden();
});

describe('translation linking', function () {
    it('links the malayalam and english versions of a question', function () {
        $malayalam = Question::factory()->medium(App\Enums\Medium::Malayalam)->withOptions()->create();
        $english = Question::factory()->medium(App\Enums\Medium::English)->withOptions()->create();

        $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/questions/{$malayalam->id}/link-translation", [
                'question_id' => $english->id,
            ])->assertOk();

        $malayalam->refresh();
        $english->refresh();

        expect($malayalam->translation_group_id)->not->toBeNull()
            ->and($english->translation_group_id)->toBe($malayalam->translation_group_id)
            // The group is what lets M3 retire both at once.
            ->and($malayalam->translationGroupIds())
            ->toEqualCanonicalizing([$malayalam->id, $english->id]);
    });

    it('refuses to link two questions in the same medium', function () {
        $first = Question::factory()->medium(App\Enums\Medium::Malayalam)->create();
        $second = Question::factory()->medium(App\Enums\Medium::Malayalam)->create();

        $response = $this->actingAs($this->admin)
            ->postJson("/api/v1/admin/questions/{$first->id}/link-translation", [
                'question_id' => $second->id,
            ]);

        $response->assertStatus(422);
        expect($response)->toBeErrorEnvelope('SAME_MEDIUM');
    });

    it('leaves an unlinked question in a group of its own', function () {
        $question = Question::factory()->create();

        expect($question->translation_group_id)->toBeNull()
            ->and($question->translationGroupIds())->toBe([$question->id]);
    });
});
