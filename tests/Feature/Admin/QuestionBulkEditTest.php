<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Models\DailyQuiz;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Models\Topic;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->admin = User::factory()->admin()->create();
    $this->grade = fn (int $n): int => Grade::query()->where('number', $n)->value('id');
});

function bulkEdit(User $user, array $ids, array $changes = [], array $extra = []): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson(route('admin.questions.update.bulk'), [
        'ids' => $ids, 'changes' => $changes, ...$extra,
    ]);
}

it('changes only the ticked fields on every selected question', function () {
    $questions = Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->create(['difficulty' => Difficulty::Easy, 'year' => 2020, 'source' => 'Old paper']);

    bulkEdit($this->admin, $questions->modelKeys(), [
        'grade_id' => ($this->grade)(7),
        'difficulty' => Difficulty::Hard->value,
    ])->assertOk()->assertJsonCount(3, 'updated');

    foreach ($questions as $question) {
        $question->refresh();
        expect($question->grade_id)->toBe(($this->grade)(7))
            ->and($question->difficulty)->toBe(Difficulty::Hard)
            // Not ticked, so untouched.
            ->and($question->year)->toBe(2020)
            ->and($question->source)->toBe('Old paper');
    }
});

it('clears a nullable field when it is sent as null', function () {
    $level = Level::query()->where('level_number', 3)->firstOrFail();
    $question = Question::factory()->inGrade(4)->create(['level_id' => $level->id]);

    bulkEdit($this->admin, [$question->id], ['grade_id' => null, 'level_id' => null])->assertOk();

    expect($question->refresh()->grade_id)->toBeNull()->and($question->level_id)->toBeNull();
});

it('moves translation twins with the placement fields but not the others', function () {
    $group = (string) Str::uuid();
    $ml = Question::factory()->inGrade(4)->medium(Medium::Malayalam)->create(['translation_group_id' => $group, 'source' => 'A']);
    $en = Question::factory()->inGrade(4)->medium(Medium::English)->create(['translation_group_id' => $group, 'source' => 'A']);

    bulkEdit($this->admin, [$ml->id], ['grade_id' => ($this->grade)(6), 'source' => 'B'])
        ->assertOk()
        ->assertJsonPath('twins', 1);

    expect($en->refresh()->grade_id)->toBe(($this->grade)(6))
        ->and($en->source)->toBe('A')
        ->and($ml->refresh()->source)->toBe('B');
});

it('skips questions in a daily quiz when pinning a level or making them premium', function () {
    $inQuiz = Question::factory()->inGrade(4)->create();
    $free = Question::factory()->inGrade(4)->create();

    DailyQuiz::query()->create(['date' => today(), 'grade_id' => ($this->grade)(4), 'medium' => Medium::Malayalam])
        ->questions()->attach($inQuiz->id, ['position' => 1]);

    $level = Level::query()->where('level_number', 2)->firstOrFail();

    bulkEdit($this->admin, [$inQuiz->id, $free->id], ['level_id' => $level->id])
        ->assertOk()
        ->assertJsonPath('updated', [$free->id])
        ->assertJsonPath('skipped.daily_quiz', 1);

    bulkEdit($this->admin, [$inQuiz->id, $free->id], ['is_premium' => true])
        ->assertJsonPath('skipped.daily_quiz', 1);

    expect($inQuiz->refresh()->level_id)->toBeNull()
        ->and($inQuiz->is_premium)->toBeFalse()
        ->and($free->refresh()->level_id)->toBe($level->id)
        ->and($free->is_premium)->toBeTrue();

    // Taking premium OFF a daily-quiz question narrows nothing, so it goes through.
    bulkEdit($this->admin, [$inQuiz->id], ['is_premium' => false, 'difficulty' => 'hard'])
        ->assertJsonPath('updated', [$inQuiz->id]);
});

it('keeps subject and topic consistent', function () {
    $maths = Subject::query()->where('code', 'MATHS')->value('id');
    $evs = Subject::query()->where('code', 'EVS')->value('id');
    $fractions = Topic::query()->create(['subject_id' => $maths, 'name' => ['en' => 'Fractions', 'ml' => 'ഭിന്നസംഖ്യ'], 'is_active' => true]);
    $plants = Topic::query()->create(['subject_id' => $evs, 'name' => ['en' => 'Plants', 'ml' => 'സസ്യങ്ങൾ'], 'is_active' => true]);

    $question = Question::factory()->subject('EVS')->create(['topic_id' => $plants->id]);

    // A topic from another subject is refused.
    bulkEdit($this->admin, [$question->id], ['subject_id' => $evs, 'topic_id' => $fractions->id])->assertStatus(422);
    // A topic without its subject is refused.
    bulkEdit($this->admin, [$question->id], ['topic_id' => $fractions->id])->assertStatus(422);

    bulkEdit($this->admin, [$question->id], ['subject_id' => $maths, 'topic_id' => $fractions->id])->assertOk();
    expect($question->refresh()->subject_id)->toBe($maths)->and($question->topic_id)->toBe($fractions->id);

    // A new subject with no topic clears the old one.
    bulkEdit($this->admin, [$question->id], ['subject_id' => $evs])->assertOk();
    expect($question->refresh()->subject_id)->toBe($evs)->and($question->topic_id)->toBeNull();
});

it('adds to and removes from a set, skipping questions in the other medium', function () {
    $set = QuestionGroup::factory()->medium(Medium::Malayalam)->create();
    $existing = Question::factory()->medium(Medium::Malayalam)->create();
    $set->questions()->attach($existing->id, ['order' => 5]);

    $ml = Question::factory()->medium(Medium::Malayalam)->create();
    $en = Question::factory()->medium(Medium::English)->create();
    $any = Question::factory()->create(['medium' => null]);

    bulkEdit($this->admin, [$ml->id, $en->id, $any->id], [], ['add_group_id' => $set->id])
        ->assertOk()
        ->assertJsonPath('skipped.group_medium', 1);

    expect($ml->groups()->pluck('question_groups.id')->all())->toBe([$set->id])
        ->and($any->groups()->count())->toBe(1)
        ->and($en->groups()->count())->toBe(0)
        // Appended after what was already there.
        ->and((int) $ml->groups()->first()->pivot->order)->toBeGreaterThan(5);

    bulkEdit($this->admin, [$ml->id, $existing->id], [], ['remove_group_id' => $set->id])->assertOk();

    expect($set->questions()->pluck('questions.id')->all())->toBe([$any->id]);
});

it('refuses an empty edit and more than 200 ids', function () {
    $question = Question::factory()->create();

    bulkEdit($this->admin, [$question->id], [])->assertStatus(422)->assertJsonPath('message', 'Tick at least one thing to change.');
    bulkEdit($this->admin, range(1, 201), ['difficulty' => 'easy'])->assertStatus(422);
});

it('lets a content editor edit fields but not archive', function () {
    $editor = tap(User::factory()->create(), fn (User $u) => $u->syncRoles(['content_editor']));
    $question = Question::factory()->create();

    bulkEdit($editor, [$question->id], ['difficulty' => 'hard'])->assertOk()->assertJsonPath('updated', [$question->id]);

    $this->actingAs($editor)->postJson(route('admin.questions.archive.bulk'), ['ids' => [$question->id]])
        ->assertOk()
        ->assertJsonPath('refused', 1);

    expect($question->refresh()->status)->toBe(ContentStatus::Active);
});

it('archives the ticked questions', function () {
    $questions = Question::factory()->count(2)->create();

    $this->actingAs($this->admin)->postJson(route('admin.questions.archive.bulk'), ['ids' => $questions->modelKeys()])
        ->assertOk()
        ->assertJsonCount(2, 'archived');

    expect(Question::query()->where('status', ContentStatus::Archived)->count())->toBe(2);
});

it('shows the Edit selected panel on the listing', function () {
    Question::factory()->create();

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertOk()
        ->assertSee('Edit selected…')
        ->assertSee('<dialog id="bulk-edit"', false);
});

it('shows level, difficulty, topic, exam category and flags in the listing row', function () {
    $level = Level::query()->where('level_number', 3)->firstOrFail();
    $maths = Subject::query()->where('code', 'MATHS')->value('id');
    $topic = Topic::query()->create(['subject_id' => $maths, 'name' => ['en' => 'Fractions', 'ml' => 'ഭിന്നസംഖ്യ'], 'is_active' => true]);
    $category = App\Models\ExamCategory::query()->firstOrFail();
    $set = QuestionGroup::factory()->create(['name' => 'Monsoon reading set']);

    $question = Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Hard)->create([
        'level_id' => $level->id, 'topic_id' => $topic->id, 'exam_category_id' => $category->id,
        'is_premium' => true, 'is_general' => false, 'year' => 2024, 'source' => 'LSS paper',
    ]);
    $set->questions()->attach($question->id, ['order' => 1]);

    Question::factory()->create(['level_id' => null]);

    $this->actingAs($this->admin)->get(route('admin.questions.index'))
        ->assertOk()
        ->assertSee('Type / Level')
        ->assertSee('Level 3')
        ->assertSee('Any level')
        ->assertSee('Hard')
        ->assertSee('Fractions')
        ->assertSee($category->code)
        ->assertSee('Premium')
        ->assertSee('Only in sets')
        ->assertSee('Monsoon reading set')
        ->assertSee('LSS paper · 2024');
});
