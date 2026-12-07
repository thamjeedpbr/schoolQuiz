<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Models\Question;
use App\Models\Setting;
use App\Models\User;
use App\Support\AppSettings;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Whether the answer response carries the explanation: a site-wide switch under
 * Settings (off by default) AND the question's own `show_explanation` (on by
 * default). Both must be on.
 */

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

function answerForExplanation(Question $question): ?string
{
    $student = makeStudent(4);

    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();

    $response = actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options[0]->id],
        'time_taken_ms' => 4000,
    ])->assertOk();

    expect(array_key_exists('explanation', $response->json('data')))->toBeTrue();

    return $response->json('data.explanation');
}

function questionWithExplanation(array $attributes = []): Question
{
    return Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Easy)
        ->withOptions(4, correctIndex: 0)
        ->create(['explanation' => 'Because 2 + 2 is 4.'] + $attributes);
}

it('hides explanations until an administrator switches them on', function () {
    $question = questionWithExplanation();

    expect(Question::query()->find($question->id)->show_explanation)->toBeTrue()
        ->and(AppSettings::showAnswerExplanations())->toBeFalse()
        ->and(answerForExplanation($question))->toBeNull();
});

it('shows the explanation once the setting is on', function () {
    AppSettings::set(AppSettings::SHOW_ANSWER_EXPLANATIONS, true);

    expect(answerForExplanation(questionWithExplanation()))->toBe('Because 2 + 2 is 4.');
});

it('keeps a hidden question\'s explanation back even with the setting on', function () {
    AppSettings::set(AppSettings::SHOW_ANSWER_EXPLANATIONS, true);

    expect(answerForExplanation(questionWithExplanation(['show_explanation' => false])))->toBeNull();
});

describe('the settings screen', function () {
    it('lets an admin switch explanations on and off', function () {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->get(route('admin.settings.index'))
            ->assertOk()
            ->assertSee('Show the explanation after a student answers');

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), ['show_answer_explanations' => '1'])
            ->assertRedirect(route('admin.settings.index'));

        expect(AppSettings::showAnswerExplanations())->toBeTrue()
            ->and(Setting::query()->where('key', 'show_answer_explanations')->value('updated_by'))->toBe($admin->id);

        $this->actingAs($admin)
            ->put(route('admin.settings.update'), ['show_answer_explanations' => '0'])
            ->assertRedirect();

        expect(AppSettings::showAnswerExplanations())->toBeFalse();
    });

    it('is closed to a content editor', function () {
        $editor = tap(User::factory()->create(), fn ($u) => $u->syncRoles(['content_editor']));

        $this->actingAs($editor)->get(route('admin.settings.index'))->assertForbidden();
        $this->actingAs($editor)
            ->put(route('admin.settings.update'), ['show_answer_explanations' => '1'])
            ->assertForbidden();

        expect(AppSettings::showAnswerExplanations())->toBeFalse();
    });
});

it('saves the per-question switch from the question form', function () {
    $admin = User::factory()->admin()->create();
    $question = questionWithExplanation();

    $this->actingAs($admin)->get(route('admin.questions.edit', $question))
        ->assertOk()
        ->assertSee('Show the explanation after answering');

    $this->actingAs($admin)->postJson(route('admin.questions.update.bulk'), [
        'ids' => [$question->id],
        'changes' => ['show_explanation' => false],
    ])->assertOk();

    expect($question->fresh()->show_explanation)->toBeFalse();
});

it('shows each explanation in the question list with a switch to hide or restore it', function () {
    $admin = User::factory()->admin()->create();
    $question = questionWithExplanation();

    $this->actingAs($admin)->get(route('admin.questions.index'))
        ->assertOk()
        ->assertSee('Because 2 + 2 is 4.')
        ->assertSee('Explanations are switched');

    $this->actingAs($admin)->post(route('admin.questions.explanation.toggle', $question))->assertRedirect();
    expect($question->fresh()->show_explanation)->toBeFalse();

    $this->actingAs($admin)->get(route('admin.questions.index', ['explanation' => 'hidden']))
        ->assertOk()->assertSee('Because 2 + 2 is 4.');
    $this->actingAs($admin)->get(route('admin.questions.index', ['explanation' => 'shown']))
        ->assertOk()->assertDontSee('Because 2 + 2 is 4.');

    $this->actingAs($admin)->post(route('admin.questions.explanation.toggle', $question))->assertRedirect();
    expect($question->fresh()->show_explanation)->toBeTrue()
        // The text itself is never touched by the switch.
        ->and($question->fresh()->explanation)->toBe('Because 2 + 2 is 4.');
});
