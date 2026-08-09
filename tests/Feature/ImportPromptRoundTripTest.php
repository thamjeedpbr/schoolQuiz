<?php

declare(strict_types=1);

use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\Subject;
use App\Services\Import\ImportPromptBuilder;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->builder = app(ImportPromptBuilder::class);
    $this->subject = Subject::query()->where('code', 'MATHS')->firstOrFail();
});

/**
 * The header and worked row the prompt shows the model, pulled back out of it.
 *
 * Parsed from the prompt text rather than rebuilt, so this really is the thing
 * an editor would paste - if the example drifts from what the importer reads,
 * these tests are what notices.
 *
 * @return list<list<string>>
 */
function exampleRows(string $prompt): array
{
    $section = substr($prompt, (int) strpos($prompt, '=== EXAMPLE'));

    $rows = [];

    foreach (explode("\n", $section) as $line) {
        if (str_contains($line, "\t")) {
            $rows[] = explode("\t", $line);
        }
    }

    return $rows;
}

/**
 * Writes the prompt's own example out as a sheet and runs the real importer.
 *
 * Goes through the service rather than `questions:import` on purpose: the
 * command exits 0 even when every row was rejected, so asserting on its exit
 * status would pass a prompt the importer cannot read at all. What matters is
 * that NOTHING failed, and only the ImportResult knows that.
 */
function importExample(string $prompt): void
{
    $rows = exampleRows($prompt);

    expect($rows)->not->toBeEmpty('the prompt showed no worked row');

    $path = storage_path('app/'.uniqid('prompt_').'.csv');
    $handle = fopen($path, 'w');

    foreach ($rows as $row) {
        fputcsv($handle, $row, escape: '');
    }

    fclose($handle);

    try {
        $result = app(App\Services\Import\QuestionImporter::class)->import($path);
    } finally {
        File::delete($path);
    }

    expect($result->errors)->toBe([], 'the prompt described a sheet the importer rejected')
        ->and($result->total())->toBeGreaterThan(0, 'the prompt produced no importable rows');
}

/*
|--------------------------------------------------------------------------
| The prompt describes a sheet the importer can actually read
|--------------------------------------------------------------------------
|
| The prompt names its own columns rather than pasting the 27-column template,
| so the two can drift apart with nothing to catch it. Feeding the prompt's own
| worked example back through the real importer is what stops that: rename a
| column in QuestionImporter and these fail.
*/

it('produces a sheet the importer accepts, for every question type', function (string $type) {
    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::from($type),
        difficulty: 'easy',
        mediums: ['ml'],
        subject: $this->subject,
        grade: Grade::query()->where('number', 4)->firstOrFail(),
    );

    importExample($prompt);

    $question = Question::query()->latest('id')->firstOrFail();

    expect($question->type->value)->toBe($type)
        ->and($question->subject_id)->toBe($this->subject->id)
        ->and($question->grade->number)->toBe(4);

    // The answer key survived, in whichever place this type keeps it.
    if ($question->type->usesOptions()) {
        expect($question->options()->count())->toBeGreaterThanOrEqual(2)
            ->and($question->correctOptions()->count())->toBe(1);
    } else {
        expect($question->payload)->not->toBeEmpty();
    }
})->with(['mcq', 'true_false', 'match', 'fill_blank']);

it('explains every column it puts in the header', function (string $type) {
    // A column named in the header with nothing said about it is where a model
    // guesses - and a guessed `correct` value is a whole batch with the wrong
    // answer key that still imports cleanly.
    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::from($type),
        difficulty: 'easy',
        mediums: ['ml', 'en'],
        subject: $this->subject,
        grade: Grade::query()->where('number', 4)->firstOrFail(),
        examCategory: ExamCategory::query()->where('code', 'LSS')->firstOrFail(),
        year: 2023,
        source: 'LSS 2023 paper',
        questionGroup: QuestionGroup::factory()->create(['medium' => 'en']),
        level: Level::query()->where('level_number', 3)->firstOrFail(),
    );

    $lines = explode("\n", $prompt);

    // The header is the first tab-separated line in the prompt.
    $header = [];

    foreach ($lines as $line) {
        if (str_contains($line, "\t")) {
            $header = explode("\t", $line);
            break;
        }
    }

    expect($header)->not->toBeEmpty();

    $documented = [];
    $inGuide = false;

    foreach ($lines as $line) {
        if (str_starts_with($line, '=== WHAT GOES IN EACH COLUMN')) {
            $inGuide = true;

            continue;
        }

        if ($inGuide && str_starts_with($line, '===')) {
            break;
        }

        if (! $inGuide || ! preg_match('/^([a-z_0-9 …]+): /u', $line, $matches)) {
            continue;
        }

        $label = trim($matches[1]);

        // "option_1 … option_4" documents all four.
        if (! str_contains($label, '…')) {
            $documented[] = $label;

            continue;
        }

        [$from, $to] = array_map('trim', explode('…', $label));

        preg_match('/^([a-z_]+_)(\d+)$/', $from, $start);
        preg_match('/(\d+)$/', $to, $end);

        foreach (range((int) $start[2], (int) $end[1]) as $n) {
            $documented[] = $start[1].$n;
        }
    }

    expect(array_diff($header, $documented))->toBe([]);
})->with(['mcq', 'true_false', 'match', 'fill_blank']);

it('marks the right option correct, not merely some option', function () {
    // The `correct` column is a 1-based index into option_1..option_4, and an
    // off-by-one here would import a whole batch with the wrong answer key -
    // silently, because every other check would still pass.
    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['en'],
        subject: $this->subject,
    );

    importExample($prompt);

    $question = Question::query()->with('options')->latest('id')->firstOrFail();

    // The worked example answers "What is the capital of Kerala?" with option 2.
    expect($question->correctOptions()->first()->body)->toBe('Thiruvananthapuram')
        ->and($question->options[1]->body)->toBe('Thiruvananthapuram');
});

it('carries the level through the prompt and into the question', function () {
    $level = Level::query()->where('level_number', 3)->firstOrFail();

    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['en'],
        subject: $this->subject,
        level: $level,
    );

    expect($prompt)->toContain('level')
        ->and($prompt)->toContain('always 3');

    importExample($prompt);

    expect(Question::query()->latest('id')->value('level_id'))->toBe($level->id);
});

it('carries set membership and the feed flag through', function () {
    $group = QuestionGroup::query()->create([
        'type' => 'read_and_answer',
        'medium' => 'en',
        'name' => 'The Kingfisher',
        'reference_text' => 'The kingfisher waited on the low branch.',
        'is_active' => true,
        'order' => 0,
    ]);

    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['en'],
        subject: $this->subject,
        questionGroup: $group,
    );

    // The passage has to be IN the prompt, or the model writes about the title.
    expect($prompt)->toContain('The kingfisher waited on the low branch.')
        ->and($prompt)->toContain('NOTHING else');

    importExample($prompt);

    $question = Question::query()->latest('id')->firstOrFail();

    expect($question->groups()->pluck('question_groups.id')->all())->toBe([$group->id])
        ->and($question->is_general)->toBeFalse();
});

it('pairs the two language rows when both mediums are asked for', function () {
    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['ml', 'en'],
        subject: $this->subject,
    );

    importExample($prompt);

    $questions = Question::query()->latest('id')->limit(2)->get();

    expect($questions)->toHaveCount(2)
        // Two rows, one per language, tied by the `group` column into one
        // translation group - so answering one retires the other.
        ->and($questions->pluck('medium')->map->value->sort()->values()->all())->toBe(['en', 'ml'])
        ->and($questions->pluck('translation_group_id')->unique())->toHaveCount(1)
        ->and($questions->first()->translation_group_id)->not->toBeNull();
});

it('keeps the year, source and exam tag it promised to fill in', function () {
    $exam = ExamCategory::query()->where('code', 'LSS')->firstOrFail();

    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['en'],
        subject: $this->subject,
        examCategory: $exam,
        year: 2023,
        source: 'LSS 2023 paper',
    );

    importExample($prompt);

    $question = Question::query()->latest('id')->firstOrFail();

    expect($question->year)->toBe(2023)
        ->and($question->source)->toBe('LSS 2023 paper')
        ->and($question->exam_category_id)->toBe($exam->id);
});

it('leaves the class empty when the prompt is for any class', function () {
    $prompt = $this->builder->build(
        count: 5,
        type: QuestionType::Mcq,
        difficulty: 'easy',
        mediums: ['en'],
        subject: $this->subject,
        grade: null,
    );

    expect($prompt)->toContain('leave empty');

    importExample($prompt);

    // Null is a deliberate answer here - "any class", not missing data.
    expect(Question::query()->latest('id')->value('grade_id'))->toBeNull();
});

it('never offers image identification, which no model can supply', function () {
    // The picture cannot come out of a chat window, so a prompt for it would
    // produce questions that are unanswerable the moment they are published.
    expect(collect(QuestionType::options())->keys())->toContain('image_identify');

    $this->actingAs(App\Models\User::factory()->admin()->create())
        ->get(route('admin.questions.import.prompt'))
        ->assertOk()
        ->assertDontSee('>Image Identification<', false);
});
