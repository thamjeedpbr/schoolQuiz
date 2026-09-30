<?php

declare(strict_types=1);

use App\Models\DailyQuiz;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\QuestionResponse;
use App\Models\School;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Models\UserQuestionState;
use App\Models\XpTransaction;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);
});

/**
 * A bank with a group, a daily quiz and a student who has answered from both
 * the feed and the daily quiz - every table the command is meant to reach.
 */
function bankWithHistory(): Student
{
    $student = makeStudent(4);

    $questions = Question::factory()->count(6)->inGrade(4)->subject('MATHS')->withOptions()->create(['medium' => null]);

    QuestionGroup::factory()->create()->questions()->sync($questions->take(2)->modelKeys());

    // Served first, because an answer to a question that was never handed out
    // is refused.
    $served = Question::query()->with('options')->findOrFail(
        actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk()->json('data.0.id'),
    );

    actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $served->id,
        'answer' => ['option_id' => $served->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 5000,
    ])->assertSuccessful();

    $daily = Question::query()->with('options')->findOrFail(
        actingAsStudent($student)->getJson('/api/v1/daily-quiz')->assertOk()->json('data.questions.0.id'),
    );

    actingAsStudent($student)->postJson('/api/v1/daily-quiz/answers', [
        'question_id' => $daily->id,
        'answer' => ['option_id' => $daily->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 1500,
    ])->assertSuccessful();

    return $student->refresh();
}

it('empties the bank and the answer history, and nothing else', function () {
    $student = bankWithHistory();

    $accounts = User::query()->count();
    $subjects = Subject::query()->count();
    $grades = Grade::query()->count();

    $this->artisan('quiz:clear-questions', ['--force' => true])->assertSuccessful();

    expect(Question::query()->count())->toBe(0)
        ->and(DB::table('question_options')->count())->toBe(0)
        ->and(QuestionGroup::query()->count())->toBe(0)
        ->and(DB::table('question_group_question')->count())->toBe(0)
        ->and(DailyQuiz::query()->count())->toBe(0)
        ->and(DB::table('daily_quiz_question')->count())->toBe(0)
        ->and(DB::table('daily_quiz_answers')->count())->toBe(0)
        ->and(QuestionResponse::query()->count())->toBe(0)
        ->and(UserQuestionState::query()->count())->toBe(0);

    expect(User::query()->count())->toBe($accounts)
        ->and(Student::query()->count())->toBe(1)
        ->and(Subject::query()->count())->toBe($subjects)
        ->and(Grade::query()->count())->toBe($grades);

    // Without --scores, what the answers earned is left exactly as it was.
    $after = $student->fresh();

    expect($after->points_total)->toBe($student->points_total)->toBeGreaterThan(0)
        ->and($after->xp_total)->toBe($student->xp_total)
        ->and($after->total_answered)->toBe(2)
        ->and(DB::table('daily_student_stats')->count())->toBeGreaterThan(0);
});

it('resets what the answers earned when asked, and keeps XP that came from elsewhere', function () {
    $student = bankWithHistory();

    // A daily reward: XP the bank had no part in.
    XpTransaction::query()->create(['student_id' => $student->id, 'amount' => 40, 'reason' => 'daily_reward']);
    $student->increment('xp_total', 40);

    $this->artisan('quiz:clear-questions', ['--force' => true, '--scores' => true])->assertSuccessful();

    $after = $student->fresh();

    expect($after->points_total)->toBe(0)
        ->and($after->total_answered)->toBe(0)
        ->and($after->total_correct)->toBe(0)
        ->and($after->streak_current)->toBe(0)
        ->and($after->last_activity_date)->toBeNull()
        ->and($after->xp_total)->toBe(40)
        ->and($after->level)->toBe(Level::forXp(40)?->level_number ?? 1);

    expect(XpTransaction::query()->pluck('reason')->all())->toBe(['daily_reward'])
        ->and(DB::table('daily_student_stats')->count())->toBe(0)
        ->and(DB::table('leaderboard_entries')->count())->toBe(0)
        ->and(DB::table('student_subject_progress')->count())->toBe(0)
        ->and(DB::table('badge_student')->count())->toBe(0);
});

it('removes question images and leaves other uploads alone', function () {
    Storage::fake(config('media-library.disk_name'));

    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()->create();
    $question->addMedia(UploadedFile::fake()->image('q.png'))->toMediaCollection(Question::IMAGE);

    $school = School::factory()->create();
    DB::table('media')->insert([
        ...collect(Media::query()->firstOrFail()->getAttributes())->except('id')->all(),
        'uuid' => (string) Str::uuid(),
        'model_type' => $school->getMorphClass(),
        'model_id' => $school->id,
    ]);

    $this->artisan('quiz:clear-questions', ['--force' => true])->assertSuccessful();

    expect(Media::query()->pluck('model_type')->all())->toBe([$school->getMorphClass()]);
});

it('deletes nothing on a dry run, or when the confirmation is declined', function () {
    bankWithHistory();

    $this->artisan('quiz:clear-questions', ['--dry-run' => true])->assertSuccessful();
    expect(Question::query()->count())->toBe(6);

    $this->artisan('quiz:clear-questions')
        ->expectsConfirmation('Delete all of the above from ['.DB::connection()->getDatabaseName().']? This cannot be undone.', 'no')
        ->assertFailed();

    expect(Question::query()->count())->toBe(6)
        ->and(QuestionResponse::query()->count())->toBe(2);
});
