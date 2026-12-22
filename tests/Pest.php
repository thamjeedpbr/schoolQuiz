<?php

declare(strict_types=1);

use App\Actions\IssueStudentToken;
use App\Actions\StartTrial;
use App\Enums\Feature;
use App\Models\ExamCategory;
use App\Models\Plan;
use App\Models\Question;
use App\Models\School;
use App\Models\Student;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * What every registration must carry beyond names and credentials: the school
 * with its district and sub-district, and the gender.
 *
 * @return array{district_id: int, sub_district_id: int, school_id: int, gender: string}
 */
function registrationFields(?School $school = null): array
{
    $school ??= School::factory()->create();

    return [
        'district_id' => $school->district_id,
        'sub_district_id' => $school->sub_district_id,
        'school_id' => $school->id,
        'gender' => 'female',
    ];
}

/**
 * Pull from the feed until the given question is the one handed out.
 *
 * The feed serves one question at a time in a randomised order, so a test that
 * wants to answer a particular question has to ask for it. Returns false if the
 * question never comes up, which usually means it is not eligible.
 */
function serveUntil(Student $student, Question $question, int $tries = 25): bool
{
    for ($i = 0; $i < $tries; $i++) {
        $response = actingAsStudent($student)->getJson('/api/v1/feed/next');

        if ($response->status() !== 200) {
            return false;
        }

        if (collect($response->json('data'))->contains('id', $question->id)) {
            return true;
        }
    }

    return false;
}

/**
 * Make a student on a brand-new account - the common case in tests.
 */
/**
 * Adds features to the FREE plan - what a lapsed or never-paid account gets.
 * Needs PlanSeeder, which creates that row.
 */
function freeTierIncludes(Feature ...$features): void
{
    $plan = Plan::free() ?? throw new RuntimeException('Seed PlanSeeder first.');

    $plan->forceFill([
        'features' => array_values(array_unique([
            ...($plan->features ?? []),
            ...array_map(fn (Feature $f): string => $f->value, $features),
        ])),
    ])->save();
}

/**
 * A live question in a subject, readable in either medium.
 *
 * The student subject list only shows subjects with something to serve, so a
 * test that reads that list needs a question behind each subject it expects.
 */
function questionIn(string $subjectCode, ?int $gradeNumber = 4): Question
{
    $factory = Question::factory()->subject($subjectCode)->withOptions();

    // Null is "no class" and must be written as such: the factory otherwise
    // picks a random class, which made a test pass or fail on the dice.
    return ($gradeNumber === null ? $factory->state(['grade_id' => null]) : $factory->inGrade($gradeNumber))
        ->create(['medium' => null]);
}

/**
 * Puts a student on an exam category by hand, whatever their class says. The
 * lock is what stops the class from moving them straight back.
 *
 * Live, every class is LSS for now; the test seed keeps the real map (USS =
 * classes 5-7, NMMS = 8-10), so a test about something else that uses an older
 * child puts them on LSS to share a category with its questions.
 */
function onExamCategory(Student $student, string $code): Student
{
    $student->update([
        'exam_category_id' => ExamCategory::query()->where('code', $code)->value('id'),
        'exam_category_locked' => true,
    ]);

    return $student->refresh();
}

function makeStudent(int $classNumber = 4, array $attributes = []): Student
{
    $account = User::factory()->create();
    $account->assignRole('student');

    $student = Student::factory()
        ->forAccount($account)
        ->inGrade($classNumber)
        ->create($attributes);

    // Registration always starts a trial, so a test account without one is not a
    // simpler case - it is a LAPSED account, and every feed test would quietly
    // run against a five-answer daily cap.
    app(StartTrial::class)($account);

    return $student;
}

/**
 * The subscription a test means by "the family's": the given student's - or the
 * account's default student's - current one, read fresh from the database.
 * Subscriptions belong to the student now, one per exam category.
 */
function subscriptionOf(User|Student $who): ?Subscription
{
    $student = $who instanceof Student ? $who->fresh() : $who->fresh()?->defaultStudent();

    return $student?->currentSubscription();
}

/**
 * Act as the ACCOUNT, with a token bound to no child.
 *
 * This is what the app holds before a child is chosen, and what every
 * account-level endpoint - students, devices, the inbox, the subscription - is
 * reached with.
 */
function actingAsAccount(User $account): TestCase
{
    $token = app(IssueStudentToken::class)($account);

    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', "Bearer {$token}");
}

/**
 * Act as a student, using a token bound to them.
 *
 * Tests go through a real token rather than actingAs() because the student is
 * carried BY the token - that binding is the thing under test.
 */
function actingAsStudent(Student $student): TestCase
{
    $token = app(IssueStudentToken::class)($student->account, $student);

    // The guard caches the resolved user for the lifetime of the test container,
    // so switching student mid-test would otherwise keep the previous one.
    // Production gets a fresh container per request.
    app('auth')->forgetGuards();

    return test()->withHeader('Authorization', "Bearer {$token}");
}

/*
|--------------------------------------------------------------------------
| Shared expectations
|--------------------------------------------------------------------------
| The response envelope is a contract with the Flutter and Vue clients, so it
| gets first-class expectations rather than ad-hoc assertions per test.
*/

expect()->extend('toBeSuccessEnvelope', function () {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'message', 'data', 'meta'])
        ->and($json['success'])->toBeTrue();

    return $this;
});

expect()->extend('toBePaginatedEnvelope', function () {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'data', 'meta'])
        ->and($json['success'])->toBeTrue()
        ->and($json['data'])->toBeArray()
        ->and($json['meta'])->toHaveKeys(['current_page', 'per_page', 'total', 'last_page']);

    return $this;
});

expect()->extend('toBeErrorEnvelope', function (?string $errorCode = null) {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'message', 'error_code'])
        ->and($json['success'])->toBeFalse();

    if ($errorCode !== null) {
        expect($json['error_code'])->toBe($errorCode);
    }

    return $this;
});

/** A throwaway service account with a real key, so the JWT really gets signed. */
function fakeServiceAccount(): string
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    openssl_pkey_export($key, $pem);

    return (string) json_encode([
        'type' => 'service_account',
        'project_id' => 'school-quiz-test',
        'private_key_id' => 'abc',
        'private_key' => $pem,
        'client_email' => 'push@school-quiz-test.iam.gserviceaccount.com',
        'token_uri' => 'https://oauth2.googleapis.com/token',
    ]);
}

/** Google's token endpoint answers; FCM answers with whatever the test hands it. */
function fakeFcm(Closure|array|null $send = null): void
{
    Http::fake([
        'oauth2.googleapis.com/*' => Http::response(['access_token' => 'ya29.test', 'expires_in' => 3600]),
        'fcm.googleapis.com/*' => $send ?? Http::response(['name' => 'projects/school-quiz-test/messages/1']),
    ]);
}

/** @return list<array<string, mixed>> the FCM messages sent, in order */
function fcmMessages(): array
{
    return Http::recorded()
        ->filter(fn (array $pair): bool => str_contains($pair[0]->url(), 'fcm.googleapis.com'))
        ->map(fn (array $pair): array => $pair[0]->data()['message'])
        ->values()
        ->all();
}
