<?php

declare(strict_types=1);

use App\Models\Question;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;

/**
 * The two hot paths, held to a query budget.
 *
 * These are the only endpoints a child hits over and over - one per question,
 * forever - so a regression here is felt everywhere and by everybody. The
 * numbers are ceilings with room in them, not targets: this test exists to catch
 * the day somebody puts a query inside a loop, not to argue about three.
 *
 * Answering used to cost 73 queries. Twenty-one of them were the badge evaluator
 * reading and writing one row at a time, and eight were counters incremented one
 * column at a time and then re-read.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->student = makeStudent(4);
    Question::factory()->count(40)->inGrade(4)->subject('MATHS')->withOptions()->create();
});

/** Queries run by one call, with the test harness own setup excluded. */
function queriesFor(callable $call): int
{
    DB::flushQueryLog();
    DB::enableQueryLog();

    $call();

    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return $count;
}

it('serves a question without a query per anything', function () {
    // Warm: the first call of a test also creates the acting token.
    actingAsStudent($this->student)->getJson('/api/v1/feed/next')->assertOk();

    $queries = queriesFor(function () {
        actingAsStudent($this->student)->getJson('/api/v1/feed/next')->assertOk();
    });

    expect($queries)->toBeLessThanOrEqual(30);
});

it('records an answer within its query budget', function () {
    $served = actingAsStudent($this->student)->getJson('/api/v1/feed/next')->json('data.0');
    $question = Question::query()->with('options')->findOrFail($served['id']);

    $queries = queriesFor(function () use ($question) {
        actingAsStudent($this->student)->postJson('/api/v1/answers', [
            'question_id' => $question->id,
            'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
            'time_taken_ms' => 5000,
        ])->assertOk();
    });

    // Was 73 before the badge writes, the counter updates and the exam-category
    // lookup were dealt with.
    expect($queries)->toBeLessThanOrEqual(55);
});

it('writes every badge pivot in one statement', function () {
    $served = actingAsStudent($this->student)->getJson('/api/v1/feed/next')->json('data.0');
    $question = Question::query()->with('options')->findOrFail($served['id']);

    DB::flushQueryLog();
    DB::enableQueryLog();

    actingAsStudent($this->student)->postJson('/api/v1/answers', [
        'question_id' => $question->id,
        'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
        'time_taken_ms' => 5000,
    ])->assertOk();

    $badgeWrites = collect(DB::getQueryLog())
        ->filter(fn (array $entry): bool => str_contains($entry['query'], 'badge_student'))
        ->count();

    DB::disableQueryLog();

    // One read of what is already earned, one upsert of every pivot row.
    expect($badgeWrites)->toBeLessThanOrEqual(2);
});
