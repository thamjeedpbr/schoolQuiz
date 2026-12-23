<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\Banner;
use App\Models\DailyQuiz;
use App\Models\Grade;
use App\Models\Question;
use App\Models\QuestionResponse;
use App\Models\Student;
use App\Models\UserQuestionState;
use Carbon\CarbonImmutable;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    config()->set('quiz.daily_quiz.size', 3);
    config()->set('quiz.daily_quiz.points_multiplier', 2);
});

/** Answer a daily question correctly, or with the first wrong option. */
function answerDaily(Student $student, Question $question, bool $correct = true)
{
    $question->loadMissing('options');
    $option = $question->options->firstWhere('is_correct', $correct);

    return actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $option->id],
        'time_taken_ms' => 1500,
    ]);
}

function dailyQuestionIds(Student $student): array
{
    return collect(actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.questions'))
        ->pluck('id')
        ->all();
}

/*
|--------------------------------------------------------------------------
| The set
|--------------------------------------------------------------------------
*/

it('gives every student in a class the same questions in the same order', function () {
    Question::factory()->count(8)->inGrade(3)->subject('MATHS')->withOptions()->create();

    $first = makeStudent(3);
    $second = makeStudent(3);

    $ids = dailyQuestionIds($first);

    expect($ids)->toHaveCount(3)
        ->and(dailyQuestionIds($second))->toBe($ids)
        ->and(DailyQuiz::query()->count())->toBe(1);
});

it('builds a separate set for another class and another medium', function () {
    Question::factory()->count(4)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(4)->inGrade(4)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(4)->inGrade(3)->subject('MATHS')->medium(Medium::English)->withOptions()->create();

    $classThree = dailyQuestionIds(makeStudent(3));
    $classFour = dailyQuestionIds(makeStudent(4));
    $english = dailyQuestionIds(makeStudent(3, ['medium_preference' => Medium::English]));

    expect(Question::query()->whereIn('id', $classFour)->pluck('grade_id')->unique()->all())
        ->toBe([Grade::query()->where('number', 4)->value('id')])
        ->and(array_intersect($classThree, $english))->toBe([])
        ->and(DailyQuiz::query()->count())->toBe(3);
});

it('fills the set from the class itself before lower classes', function () {
    $own = Question::factory()->count(3)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(5)->inGrade(1)->subject('MATHS')->withOptions()->create();

    expect(dailyQuestionIds(makeStudent(3)))->toEqualCanonicalizing($own->pluck('id')->all());
});

it('tops the set up from lower classes when the class is short', function () {
    Question::factory()->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(5)->inGrade(1)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(5)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $ids = dailyQuestionIds(makeStudent(3));
    $numbers = Question::query()->whereIn('id', $ids)->with('grade')->get()->pluck('grade.number')->all();

    expect($ids)->toHaveCount(3)
        ->and(max($numbers))->toBeLessThanOrEqual(3);
});

it('leaves out premium, level-pinned, group-only and draft questions', function () {
    Question::factory()->inGrade(3)->withOptions()->create(['is_premium' => true]);
    Question::factory()->inGrade(3)->withOptions()->create(['is_general' => false]);
    Question::factory()->inGrade(3)->withOptions()->draft()->create();
    $ok = Question::factory()->inGrade(3)->withOptions()->create();

    expect(dailyQuestionIds(makeStudent(3)))->toBe([$ok->id]);
});

it('has five questions unless the config says otherwise', function () {
    expect((require config_path('quiz.php'))['daily_quiz']['size'])->toBe(5);
});

it('leaves out photo questions, whatever their type', function () {
    Storage::fake('public');

    Question::factory()->inGrade(3)->withOptions()->create(['type' => QuestionType::ImageIdentify]);
    Question::factory()->inGrade(3)->withOptions()->create()
        ->addMedia(UploadedFile::fake()->image('shape.png'))
        ->toMediaCollection(Question::IMAGE);
    $ok = Question::factory()->inGrade(3)->withOptions()->create();

    expect(dailyQuestionIds(makeStudent(3)))->toBe([$ok->id]);
});

it('spreads the set across subjects', function () {
    Question::factory()->count(6)->inGrade(3)->subject('MATHS')->withOptions()->create();
    Question::factory()->count(6)->inGrade(3)->subject('ENGLISH')->withOptions()->create();

    config()->set('quiz.daily_quiz.size', 4);

    $subjects = Question::query()->whereIn('id', dailyQuestionIds(makeStudent(3)))->pluck('subject_id');

    expect($subjects->countBy()->values()->sort()->values()->all())->toBe([2, 2]);
});

it('says there is no quiz when the bank has nothing for the class', function () {
    actingAsStudent(makeStudent(3))->getJson('/api/v1/daily-quiz')
        ->assertNotFound()
        ->assertJsonPath('error_code', 'NO_DAILY_QUIZ');
});

it('never includes the answers', function () {
    Question::factory()->count(3)->inGrade(3)->withOptions()->create();

    $json = actingAsStudent(makeStudent(3))->getJson('/api/v1/daily-quiz')->assertOk()->getContent();

    expect($json)->not->toContain('is_correct')
        ->and($json)->not->toContain('explanation');
});

/*
|--------------------------------------------------------------------------
| Answering
|--------------------------------------------------------------------------
*/

it('pays double points for a right answer, with no speed bonus', function () {
    $question = Question::factory()->inGrade(3)->withOptions()->create();   // easy: 5
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $question)
        ->assertOk()
        ->assertJsonPath('data.answer.is_correct', true)
        ->assertJsonPath('data.answer.points_awarded', 10)
        ->assertJsonPath('data.daily_quiz.points_earned', 10)
        ->assertJsonPath('data.daily_quiz.points_multiplier', 2);

    expect($student->refresh()->points_total)->toBe(10);
});

it('pays nothing for a wrong answer', function () {
    $question = Question::factory()->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $question, correct: false)
        ->assertOk()
        ->assertJsonPath('data.answer.is_correct', false)
        ->assertJsonPath('data.answer.points_awarded', 0);
});

it('accepts each question once, right or wrong', function () {
    $question = Question::factory()->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $question, correct: false)->assertOk();

    answerDaily($student, $question)
        ->assertStatus(409)
        ->assertJsonPath('error_code', 'DAILY_QUIZ_ALREADY_ANSWERED');

    expect(QuestionResponse::query()->where('student_id', $student->id)->count())->toBe(1);
});

it('is complete once every question is answered', function () {
    $questions = Question::factory()->count(3)->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    foreach ($questions as $i => $question) {
        $response = answerDaily($student, $question, correct: $i !== 0);
    }

    $response->assertJsonPath('data.daily_quiz.is_complete', true)
        ->assertJsonPath('data.daily_quiz.answered', 3)
        ->assertJsonPath('data.daily_quiz.correct', 2)
        ->assertJsonPath('data.daily_quiz.points_earned', 20);

    actingAsStudent($student)->getJson('/api/v1/daily-quiz')
        ->assertOk()
        ->assertJsonPath('data.is_complete', true)
        ->assertJsonCount(0, 'data.questions');
});

it('refuses a question that is not in today\'s set', function () {
    Question::factory()->count(3)->inGrade(3)->withOptions()->create();
    $other = Question::factory()->inGrade(4)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $other)
        ->assertStatus(422)
        ->assertJsonPath('error_code', 'NOT_IN_DAILY_QUIZ');
});

it('keeps one child\'s answers from finishing a classmate\'s quiz', function () {
    $question = Question::factory()->inGrade(3)->withOptions()->create();
    $first = makeStudent(3);
    $second = makeStudent(3);
    dailyQuestionIds($first);

    answerDaily($first, $question)->assertOk();

    expect(dailyQuestionIds($second))->toBe([$question->id]);
    answerDaily($second, $question)->assertOk();
});

it('leaves the feed state alone', function () {
    $question = Question::factory()->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $question)->assertOk();

    expect(UserQuestionState::query()->where('student_id', $student->id)->exists())->toBeFalse();
});

it('still respects the daily scoring cap', function () {
    config()->set('quiz.scoring.daily_cap', 0);

    $question = Question::factory()->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);
    dailyQuestionIds($student);

    answerDaily($student, $question)
        ->assertOk()
        ->assertJsonPath('data.answer.is_correct', true)
        ->assertJsonPath('data.answer.scored', false)
        ->assertJsonPath('data.answer.points_awarded', 0);
});

it('starts a new set the next day', function () {
    Question::factory()->count(6)->inGrade(3)->withOptions()->create();
    $student = makeStudent(3);

    $today = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.id');

    CarbonImmutable::setTestNow(now()->addDay());

    $tomorrow = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.id');

    CarbonImmutable::setTestNow();

    expect($tomorrow)->not->toBe($today)
        ->and(DailyQuiz::query()->count())->toBe(2);
});

it('gives no second set the same day when the class or medium changes', function (array $change) {
    Question::factory()->count(3)->inGrade(3)->withOptions()->create();
    Question::factory()->count(3)->inGrade(4)->withOptions()->create();
    Question::factory()->count(3)->inGrade(3)->medium(Medium::English)->withOptions()->create();

    $student = makeStudent(3);
    $today = actingAsStudent($student)->getJson('/api/v1/daily-quiz')->json('data.id');

    foreach (Question::query()->whereIn('id', dailyQuestionIds($student))->get() as $question) {
        answerDaily($student, $question)->assertOk();
    }

    if (isset($change['grade'])) {
        $change = ['grade_id' => Grade::query()->where('number', $change['grade'])->value('id')];
    }

    $student->refresh()->update($change);

    actingAsStudent($student->refresh())->getJson('/api/v1/daily-quiz')
        ->assertOk()
        ->assertJsonPath('data.id', $today)
        ->assertJsonPath('data.is_complete', true)
        ->assertJsonCount(0, 'data.questions');

    // Tomorrow's set follows the new class or medium.
    CarbonImmutable::setTestNow(now()->addDay());

    actingAsStudent($student)->getJson('/api/v1/daily-quiz')
        ->assertOk()
        ->assertJsonPath('data.is_complete', false)
        ->assertJsonCount(3, 'data.questions');

    CarbonImmutable::setTestNow();
})->with([
    'class' => [['grade' => 4]],
    'medium' => [['medium_preference' => Medium::English]],
]);

it('repoints only the old daily challenge banner at the daily quiz', function () {
    $daily = Banner::factory()->create(['link_url' => '/app/play']);
    $other = Banner::factory()->create(['tag' => ['en' => 'Practise'], 'link_url' => '/app/play']);

    (require database_path('migrations/2026_12_16_100000_point_daily_banner_at_daily_quiz.php'))->up();

    expect($daily->refresh()->link_url)->toBe('/app/play?daily=1')
        ->and($daily->tag['en'])->toBe('Daily Quiz')
        ->and($other->refresh()->link_url)->toBe('/app/play');
});
