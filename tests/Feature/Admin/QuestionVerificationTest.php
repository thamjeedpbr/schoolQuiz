<?php

declare(strict_types=1);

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
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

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
    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();

    $this->actingAs($editor)
        ->from(route('admin.questions.index'))
        ->post(route('admin.questions.verify', $question))
        ->assertRedirect(route('admin.questions.index'));

    expect($question->refresh()->verified_by)->toBe($editor->id);
});

it('shows verification in the status column and filters by it', function () {
    $verified = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['body' => 'Checked question', 'verified_at' => now(), 'verified_by' => $this->admin->id]);
    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create(['body' => 'Unchecked question']);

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
