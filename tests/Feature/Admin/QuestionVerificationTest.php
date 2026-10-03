<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create(['name' => 'Asha Admin']);
});

it('ticks a question as verified, recording who and when, and unticks it', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();

    $this->actingAs($this->admin)
        ->postJson(route('admin.questions.verify', $question))
        ->assertOk()
        ->assertJsonPath('verified', true)
        ->assertJson(fn ($json) => $json->where('html', fn (string $html) => str_contains($html, 'Asha Admin'))->etc());

    $question->refresh();
    expect($question->verified_at)->not->toBeNull()
        ->and($question->verified_by)->toBe($this->admin->id);

    $this->actingAs($this->admin)
        ->postJson(route('admin.questions.verify', $question))
        ->assertOk()
        ->assertJsonPath('verified', false);

    $question->refresh();
    expect($question->verified_at)->toBeNull()->and($question->verified_by)->toBeNull();
});

it('lets a content editor verify, and redirects a plain form post back', function () {
    $editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();

    $this->actingAs($editor)
        ->from(route('admin.questions.index'))
        ->post(route('admin.questions.verify', $question))
        ->assertRedirect(route('admin.questions.index'));

    expect($question->refresh()->verified_by)->toBe($editor->id);
});

it('shows verification in the status column and filters by it', function () {
    $verified = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['body' => 'Checked question', 'verified_at' => now(), 'verified_by' => $this->admin->id]);
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create(['body' => 'Unchecked question']);

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertOk()
        ->assertSee('✓ Verified')
        ->assertSee('Asha Admin')
        ->assertSee('Not verified')
        ->assertSee(route('admin.questions.details', $verified));

    $this->actingAs($this->admin)->get(route('admin.questions.index', ['verified' => 'yes']))
        ->assertSee('Checked question')->assertDontSee('Unchecked question');

    $this->actingAs($this->admin)->get(route('admin.questions.index', ['verified' => 'no']))
        ->assertSee('Unchecked question')->assertDontSee('Checked question');
});

it('does not load options for the listing', function () {
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertOk()
        ->assertViewHas('questions', fn ($page) => ! $page->first()->relationLoaded('options'));
});

it('returns one question\'s options with the correct one marked', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions(4, 2)->create();
    $correct = $question->options()->where('is_correct', true)->first();

    $this->actingAs($this->admin)->get(route('admin.questions.details', $question))
        ->assertOk()
        ->assertSee($correct->body)
        ->assertSee('✓ Correct');
});

it('shows match pairs and accepted blanks for the types without options', function () {
    $match = Question::factory()->inGrade(4)->subject('MATHS')->matchPairs(2)->create();
    $blank = Question::factory()->inGrade(4)->subject('MATHS')->fillBlank()->create();

    $this->actingAs($this->admin)->get(route('admin.questions.details', $match))
        ->assertOk()
        ->assertSee($match->payload['pairs'][0]['right']);

    $this->actingAs($this->admin)->get(route('admin.questions.details', $blank))
        ->assertOk()
        ->assertSee((array) $blank->payload['blanks'][0]['accepted']);
});

it('keeps the verify and details routes behind the panel login', function () {
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->post(route('admin.questions.verify', $question))->assertRedirect(route('admin.login'));
    $this->get(route('admin.questions.details', $question))->assertRedirect(route('admin.login'));
});

describe('only verified questions reach students', function () {
    it('never serves a published but unverified question', function () {
        $student = makeStudent(4);
        Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();

        actingAsStudent($student)->getJson('/api/v1/feed/next')->assertStatus(404);
    });

    it('serves it once somebody ticks it', function () {
        $student = makeStudent(4);
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();

        $this->actingAs($this->admin)->postJson(route('admin.questions.verify', $question))->assertOk();

        actingAsStudent($student)->getJson('/api/v1/feed/next')
            ->assertOk()
            ->assertJsonPath('data.0.id', $question->id);
    });
});

describe('deleting permanently', function () {
    it('deletes a draft nobody has verified or answered', function () {
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();

        $this->actingAs($this->admin)
            ->delete(route('admin.questions.force-destroy', $question))
            ->assertRedirect();

        expect(Question::query()->find($question->id))->toBeNull();
    });

    it('refuses a question that is published, verified, or answered', function () {
        $published = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();
        $verified = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->create();

        // Answered while it was live, then taken down and un-ticked.
        $student = makeStudent(4);
        $answered = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
        actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();
        actingAsStudent($student)->postJson('/api/v1/answers', [
            'question_id' => $answered->id,
            'answer' => ['option_id' => $answered->options->first()->id],
            'time_taken_ms' => 1000,
        ])->assertOk();
        $answered->forceFill(['status' => ContentStatus::Inactive, 'verified_at' => null])->save();

        foreach ([$published, $verified, $answered] as $question) {
            $this->actingAs($this->admin)
                ->delete(route('admin.questions.force-destroy', $question))
                ->assertForbidden();

            expect(Question::query()->find($question->id))->not->toBeNull();
        }
    });

    it('is an admin action, not an editor one', function () {
        $editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();

        $this->actingAs($editor)
            ->delete(route('admin.questions.force-destroy', $question))
            ->assertForbidden();
    });

    it('deletes in bulk only the ticked questions that qualify', function () {
        $draftA = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();
        $draftB = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();
        $published = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();
        $verified = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->create();

        $this->actingAs($this->admin)
            ->postJson(route('admin.questions.force-destroy.bulk'), [
                'ids' => [$draftA->id, $draftB->id, $published->id, $verified->id],
            ])
            ->assertOk()
            ->assertJsonPath('deleted', [$draftA->id, $draftB->id])
            ->assertJsonPath('refused', 2);

        expect(Question::query()->whereKey([$draftA->id, $draftB->id])->count())->toBe(0)
            ->and(Question::query()->whereKey([$published->id, $verified->id])->count())->toBe(2);
    });

    it('deletes nothing in bulk for an editor', function () {
        $editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
        $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();

        $this->actingAs($editor)
            ->postJson(route('admin.questions.force-destroy.bulk'), ['ids' => [$question->id]])
            ->assertOk()
            ->assertJsonPath('deleted', [])
            ->assertJsonPath('refused', 1);

        expect(Question::query()->find($question->id))->not->toBeNull();
    });

    it('offers Delete only on rows that qualify', function () {
        Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->draft()->unverified()->create();
        Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

        $html = $this->actingAs($this->admin)->get(route('admin.questions.index'))->assertOk()->getContent();

        expect(substr_count($html, '<form method="POST" data-delete-form'))->toBe(2)
            ->and(preg_match_all('/<form method="POST" data-delete-form[^>]*\shidden[\s>]/s', $html))->toBe(1);
    });
});

it('verifies and unverifies in bulk without overwriting who verified first', function () {
    $first = User::factory()->admin()->create(['name' => 'First Checker']);
    $already = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['verified_by' => $first->id]);
    $fresh = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->unverified()->create();

    $this->actingAs($this->admin)
        ->postJson(route('admin.questions.verify.bulk'), ['ids' => [$already->id, $fresh->id], 'verified' => true])
        ->assertOk()
        ->assertJsonCount(2, 'rows');

    expect($already->refresh()->verified_by)->toBe($first->id)
        ->and($fresh->refresh()->verified_by)->toBe($this->admin->id);

    $this->actingAs($this->admin)
        ->postJson(route('admin.questions.verify.bulk'), ['ids' => [$already->id, $fresh->id], 'verified' => false])
        ->assertOk();

    expect($already->refresh()->verified_at)->toBeNull()->and($fresh->refresh()->verified_at)->toBeNull();
});
