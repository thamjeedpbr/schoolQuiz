<?php

declare(strict_types=1);

use App\Enums\Medium;
use App\Models\Grade;
use App\Models\Question;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->classFour = Grade::query()->where('number', 4)->value('id');
});

it('offers both mediums for the registration dropdown', function () {
    $response = $this->getJson('/api/v1/catalog/mediums');

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope();

    expect($response->json('data'))->toBe([
        ['value' => 'ml', 'label' => 'Malayalam', 'native_label' => 'മലയാളം'],
        ['value' => 'en', 'label' => 'English', 'native_label' => 'English'],
    ]);
});

it('registers a student in the medium they picked', function (string $medium) {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Anjali',
        'student_name' => 'Ammu',
        'phone' => $medium === 'ml' ? '9847000201' : '9847000202',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'medium_preference' => $medium,
    ]);

    $response->assertCreated();
    expect($response->json('data.student.medium_preference'))->toBe($medium);
})->with(['ml', 'en']);

it('defaults to Malayalam when no medium is chosen', function () {
    $this->postJson('/api/v1/auth/register', [
        'name' => 'Default',
        'student_name' => 'Ammu',
        'phone' => '9847000203',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
    ])->assertCreated();

    expect(User::query()->where('phone', '9847000203')->first()->students()->first()->medium_preference)
        ->toBe(Medium::Malayalam);
});

it('rejects a medium that is not offered', function () {
    $response = $this->postJson('/api/v1/auth/register', [
        'name' => 'Bad',
        'student_name' => 'Ammu',
        'phone' => '9847000204',
        ...registrationFields(),
        'password' => 'secret123',
        'password_confirmation' => 'secret123',
        'grade_id' => $this->classFour,
        'medium_preference' => 'hi',
    ]);

    $response->assertStatus(422);
    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
});

it('does not re-label the interface for the child medium', function () {
    questionIn('MATHS');

    $malayalam = makeStudent(4, ['medium_preference' => 'ml']);
    $english = makeStudent(4, ['medium_preference' => 'en']);

    $nameFor = fn ($response, string $code) => collect($response->json('data'))
        ->firstWhere('code', $code)['name'];

    $inMalayalam = actingAsStudent($malayalam)->getJson('/api/v1/catalog/subjects');
    $inEnglish = actingAsStudent($english)->getJson('/api/v1/catalog/subjects');

    // The medium chooses which QUESTIONS a child gets, and nothing else. Letting
    // it drive labels too meant switching child re-labelled the whole app around
    // them - subjects, level titles, badge names. The chrome sits still.
    expect($nameFor($inMalayalam, 'MATHS'))->toBe($nameFor($inEnglish, 'MATHS'));
});

it('lets the device ask for the interface language', function () {
    questionIn('MATHS');

    $student = makeStudent(4, ['medium_preference' => 'en']);

    $inMalayalam = actingAsStudent($student)
        ->getJson('/api/v1/catalog/subjects', ['Accept-Language' => 'ml-IN,ml;q=0.9']);

    // Accept-Language still works: it is a device-wide choice, and unlike the
    // medium it does not swing when a parent switches to another child.
    expect(collect($inMalayalam->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('ഗണിതം');
});

it('defaults the interface to English when nothing is asked for', function () {
    questionIn('MATHS');

    $student = makeStudent(4, ['medium_preference' => 'ml']);

    $response = actingAsStudent($student)->getJson('/api/v1/catalog/subjects');

    expect(collect($response->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('Mathematics');
});

it('still serves questions in the child own medium', function () {
    // The half that must keep working: the medium is about the question bank.
    $malayalam = makeStudent(4, ['medium_preference' => 'ml']);

    Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->medium(Medium::Malayalam)->withOptions()->create();
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')
        ->medium(Medium::English)->withOptions()->create();

    for ($i = 0; $i < 4; $i++) {
        $response = actingAsStudent($malayalam)->getJson('/api/v1/feed/next');

        if ($response->status() !== 200) {
            break;
        }

        expect($response->json('data.0.medium'))->toBe('ml');
    }
});

/*
|--------------------------------------------------------------------------
| Questions with no language in them
|--------------------------------------------------------------------------
*/

it('serves an any-medium question to both children', function () {
    // "7 x 8 = ?" with numeric options reads identically either way, so one row
    // covers both instead of two that have to be kept in step.
    $malayalam = makeStudent(4, ['medium_preference' => Medium::Malayalam]);
    $english = makeStudent(4, ['medium_preference' => Medium::English]);

    Question::factory()->count(2)->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => null]);

    foreach ([$malayalam, $english] as $student) {
        $response = actingAsStudent($student)->getJson('/api/v1/feed/next');

        $response->assertOk();
        expect($response->json('data.0.medium'))->toBeNull();
    }
});

it('still keeps a language-bearing question to its own medium', function () {
    $english = makeStudent(4, ['medium_preference' => Medium::English]);

    Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => Medium::Malayalam]);

    // The any-medium option must not have loosened the ordinary rule.
    actingAsStudent($english)->getJson('/api/v1/feed/next')->assertStatus(404);
});

it('retires an any-medium question for the child who answered it, and nobody else', function () {
    $first = makeStudent(4, ['medium_preference' => Medium::Malayalam]);
    $second = makeStudent(4, ['medium_preference' => Medium::English]);

    $question = Question::factory()->inGrade(4)->subject('MATHS')->withOptions()
        ->create(['medium' => null]);

    actingAsStudent($first)->getJson('/api/v1/feed/next')->assertOk();

    actingAsStudent($first)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 1000,
    ])->assertOk();

    // Retired for the one who answered it. The bank is now empty for them, so
    // it comes back only as revision - flagged, and worth less.
    $again = actingAsStudent($first)->getJson('/api/v1/feed/next');

    $again->assertOk();
    expect($again->json('data.0.is_revision'))->toBeTrue();

    // Untouched for the other child, exactly as any other question would be.
    $fresh = actingAsStudent($second)->getJson('/api/v1/feed/next');

    $fresh->assertOk();
    expect($fresh->json('data.0.is_revision'))->toBeFalse();
});

it('imports "any" as a question with no medium, and blank as Malayalam', function () {
    $path = storage_path('app/'.uniqid('medium_').'.csv');

    File::put($path, <<<'CSV'
    Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct
    any,4,MATHS,mcq,7 x 8 = ?,56,54,1
    ,4,MATHS,mcq,A blank medium column?,A,B,1
    CSV);

    try {
        test()->artisan('questions:import', ['file' => $path])->assertSuccessful();
    } finally {
        File::delete($path);
    }

    expect(Question::query()->where('body', '7 x 8 = ?')->value('medium'))->toBeNull()
        // Blank keeps its old meaning. Reading it as "any" would put Malayalam
        // text in front of English students the first time somebody forgot the
        // column - a worse failure than hiding a row from half the bank.
        ->and(Question::query()->where('body', 'A blank medium column?')->value('medium'))
        ->toBe(Medium::Malayalam);
});
