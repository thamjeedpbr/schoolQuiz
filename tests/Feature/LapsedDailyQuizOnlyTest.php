<?php

declare(strict_types=1);

use App\Enums\Feature;
use App\Enums\SubscriptionStatus;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Student;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
| A family with no plan (never subscribed, or expired) plays the daily quiz,
| once a day, and nothing else. Anything else that would serve a question is
| refused with SUBSCRIPTION_REQUIRED before the question appears - the apps
| turn that into a "see plans" popup.
*/

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    config()->set('quiz.daily_quiz.size', 3);

    Question::factory()->count(10)->inGrade(4)->subject('MATHS')->withOptions()->create();
});

function expiredStudent(): Student
{
    $student = makeStudent(4);

    $student->account->subscription()->firstOrFail()->forceFill([
        'status' => SubscriptionStatus::Expired,
        'ends_at' => now()->subDay(),
    ])->save();

    return $student;
}

it('lets a lapsed child play the whole daily quiz', function () {
    $student = expiredStudent();

    $questions = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.questions');

    expect($questions)->toHaveCount(3);

    foreach ($questions as $question) {
        actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
            'question_id' => $question['id'],
            'answer' => ['option_id' => $question['options'][0]['id']],
            'time_taken_ms' => 1500,
        ])->assertOk();
    }
});

it('lets each daily question be answered only once', function () {
    $student = expiredStudent();
    $question = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.questions.0');
    $payload = [
        'question_id' => $question['id'],
        'answer' => ['option_id' => $question['options'][0]['id']],
        'time_taken_ms' => 1500,
    ];

    actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', $payload)->assertOk();

    expect(actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', $payload))
        ->toBeErrorEnvelope('DAILY_QUIZ_ALREADY_ANSWERED');
});

it('refuses the feed, journey replay and the fix-it box before a question is shown', function (string $url) {
    // Even with every play mode added to the free plan: the allowance is the
    // second gate, and by default it is 0.
    freeTierIncludes(Feature::RandomQuiz, Feature::Journey, Feature::Review);

    expect(actingAsStudent(expiredStudent())->getJson($url))
        ->toBeErrorEnvelope('SUBSCRIPTION_REQUIRED');
})->with([
    '/api/v1/feed/next',
    '/api/v1/feed/next?level=1',
    '/api/v1/feed/next?fix_it=1',
]);

it('refuses to open a question group', function () {
    freeTierIncludes(Feature::GroupQuiz);

    $group = QuestionGroup::factory()->create();
    $group->questions()->sync(Question::query()->limit(2)->pluck('id'));

    expect(actingAsStudent(expiredStudent())->getJson("/api/v1/question-groups/{$group->id}"))
        ->toBeErrorEnvelope('SUBSCRIPTION_REQUIRED');
});

it('leaves a family on its trial free to use the feed', function () {
    freeTierIncludes(Feature::RandomQuiz);

    actingAsStudent(makeStudent(4))->getJson('/api/v1/feed/next')->assertOk();
});

it('lets an admin switch a group question between group-only and the feed', function () {
    $admin = User::factory()->admin()->create();
    $group = QuestionGroup::factory()->create();
    $question = Question::factory()->inGrade(4)->withOptions()->create(['is_general' => false]);
    $group->questions()->sync([$question->id]);

    $this->actingAs($admin)->get(route('admin.question-groups.edit', $group))
        ->assertOk()->assertSee('This group only');

    $this->actingAs($admin)
        ->post(route('admin.question-groups.questions.general', [$group, $question]))
        ->assertRedirect();

    expect($question->fresh()->is_general)->toBeTrue();

    $this->actingAs($admin)->post(route('admin.question-groups.questions.general', [$group, $question]));

    expect($question->fresh()->is_general)->toBeFalse();
});

it('will not switch a question that is not in that group', function () {
    $admin = User::factory()->admin()->create();
    $group = QuestionGroup::factory()->create();
    $question = Question::factory()->inGrade(4)->withOptions()->create(['is_general' => false]);

    $this->actingAs($admin)
        ->post(route('admin.question-groups.questions.general', [$group, $question]))
        ->assertNotFound();

    expect($question->fresh()->is_general)->toBeFalse();
});
