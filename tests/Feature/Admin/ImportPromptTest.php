<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Import\ImportPromptBuilder;
use App\Services\Import\QuestionImporter;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->editor = tap(User::factory()->create(), fn ($u) => $u->syncRoles(['content_editor']));
    $this->subject = Subject::query()->firstOrFail();
    $this->grade = Grade::query()->where('number', 4)->firstOrFail();

    /** Pulls the worked example out of a prompt and writes it as a real sheet. */
    $this->sheetFromExample = function (string $prompt): string {
        $example = substr($prompt, (int) strpos($prompt, '=== EXAMPLE'));
        $lines = collect(explode("\n", $example))
            ->filter(fn (string $l): bool => str_contains($l, "\t"))
            ->map(fn (string $l): array => explode("\t", $l))
            ->values()
            ->all();

        $spreadsheet = new Spreadsheet;
        $spreadsheet->getActiveSheet()->fromArray($lines, null, 'A1');

        $path = storage_path('app/'.uniqid('prompt_').'.xlsx');
        (new Xlsx($spreadsheet))->save($path);

        return $path;
    };
});

afterEach(function () {
    foreach (File::glob(storage_path('app/prompt_*.xlsx')) as $file) {
        File::delete($file);
    }
});

describe('the prompt builder', function () {
    it('asks only for the columns the chosen type actually uses', function (string $type, array $wanted, array $unwanted) {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 5,
            type: QuestionType::from($type),
            difficulty: Difficulty::Easy->value,
            mediums: ['en'],
            subject: $this->subject,
        );

        // The header row it demands, not just any mention of the word.
        $header = collect(explode("\n", $prompt))
            ->first(fn (string $l): bool => str_starts_with($l, 'medium'."\t"));

        $columns = explode("\t", (string) $header);

        expect($columns)->toContain(...$wanted);

        foreach ($unwanted as $column) {
            expect($columns)->not->toContain($column);
        }
    })->with([
        // A match question's prompt must never mention options: every extra
        // column is another chance for a model to lose count of its tabs.
        ['mcq', ['option_1', 'option_4', 'correct'], ['blanks', 'pair_1', 'group']],
        ['true_false', ['option_1', 'option_2', 'correct'], ['option_3', 'blanks', 'pair_1']],
        ['fill_blank', ['blanks'], ['option_1', 'correct', 'pair_1']],
        ['match', ['pair_1', 'pair_3'], ['option_1', 'correct', 'blanks']],
    ]);

    it('adds the group column only when both languages are asked for', function () {
        $builder = app(ImportPromptBuilder::class);

        $one = $builder->build(count: 3, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['ml'], subject: $this->subject);

        $both = $builder->build(count: 3, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['ml', 'en'], subject: $this->subject);

        expect($one)->not->toContain('group')
            ->and($both)->toContain('group')
            // 3 questions in 2 languages is 6 rows, and saying so is the one
            // instruction models most often get wrong.
            ->and($both)->toContain('6 rows');
    });

    it('spells out the fixed values instead of describing them', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 5,
            type: QuestionType::Mcq,
            difficulty: Difficulty::Hard->value,
            mediums: ['en'],
            subject: $this->subject,
            grade: $this->grade,
            examCategory: ExamCategory::query()->firstOrFail(),
        );

        // "always MATHS", not "the subject code" - the model copies rather than
        // invents, which is the difference between an import and a bug report.
        expect($prompt)->toContain("subject: always {$this->subject->code}.")
            ->toContain('class: always 4.')
            ->toContain('difficulty: always hard.');
    });

    it('asks for an Excel file shaped like the template by default', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 5, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['en'], subject: $this->subject,
        );

        // Row 1, one header per cell, in the order the example shows - and the
        // two ways a model-built workbook imports nothing are ruled out.
        expect($prompt)->toContain('.xlsx')
            ->toContain('A1 = medium')
            ->toContain('K1 = option_4')
            ->toContain('L1 = correct')
            ->toContain('Exactly ONE worksheet')
            ->toContain('plain text')
            ->toContain('exactly 5 rows')
            // The fallback for a chat with no file tool.
            ->toContain('tab-separated table');
    });

    it('asks for a pasteable table when told to', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 5, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['en'], subject: $this->subject,
            output: ImportPromptBuilder::OUTPUT_TABLE,
        );

        expect($prompt)->toContain('Reply with a tab-separated table and NOTHING else')
            ->not->toContain('.xlsx')
            ->not->toContain('A1 = medium');
    });

    it('tells the model to leave the class empty when the questions suit any child', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 5, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['en'], subject: $this->subject, grade: null,
        );

        expect($prompt)->toContain('class: leave empty');
    });
});

describe('prompt to bank, end to end', function () {
    /*
     * The test that matters. The prompt and the importer are two descriptions of
     * one file format, written in different files, and nothing else would notice
     * them drifting apart - the prompt would keep looking sensible while every
     * sheet built from it was silently rejected.
     *
     * So: build a prompt, take the worked example it shows the model, save it as
     * a spreadsheet exactly as an editor pasting into Excel would, and import it.
     */
    it('imports the very example the prompt shows the model', function (string $type, string $output) {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 4,
            type: QuestionType::from($type),
            difficulty: Difficulty::Easy->value,
            mediums: ['en'],
            subject: $this->subject,
            grade: $this->grade,
            output: $output,
        );

        $result = app(QuestionImporter::class)->import(($this->sheetFromExample)($prompt));

        expect($result->errors)->toBe([])
            ->and($result->created)->toBe(1);

        $question = Question::query()->latest('id')->firstOrFail();

        expect($question->type->value)->toBe($type)
            ->and($question->grade_id)->toBe($this->grade->id)
            // Never published, whatever the sheet says.
            ->and($question->status)->toBe(ContentStatus::Draft);
    })->with(['mcq', 'true_false', 'fill_blank', 'match'])
        ->with([ImportPromptBuilder::OUTPUT_FILE, ImportPromptBuilder::OUTPUT_TABLE]);

    it('links the two language rows of the bilingual example', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 4, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['ml', 'en'], subject: $this->subject, grade: $this->grade,
        );

        $result = app(QuestionImporter::class)->import(($this->sheetFromExample)($prompt));

        expect($result->errors)->toBe([])
            ->and($result->created)->toBe(2);

        $questions = Question::query()->latest('id')->limit(2)->get();

        // The `group` code the prompt asks for has become a real translation
        // group, so answering one retires the other.
        expect($questions->pluck('medium')->map->value->sort()->values()->all())->toBe(['en', 'ml'])
            ->and($questions->pluck('translation_group_id')->unique())->toHaveCount(1)
            ->and($questions->first()->translation_group_id)->not->toBeNull();
    });

    it('marks the right option in the example', function () {
        $prompt = app(ImportPromptBuilder::class)->build(
            count: 4, type: QuestionType::Mcq, difficulty: 'easy',
            mediums: ['en'], subject: $this->subject,
        );

        app(QuestionImporter::class)->import(($this->sheetFromExample)($prompt));

        $question = Question::query()->with('options')->latest('id')->firstOrFail();

        // The example says correct=2 and lists Thiruvananthapuram second; if the
        // `correct` column were ever read as 0-based this would catch it.
        expect($question->options)->toHaveCount(4)
            ->and($question->options->where('is_correct', true))->toHaveCount(1)
            ->and($question->options->firstWhere('is_correct', true)->body)
            ->toBe('Thiruvananthapuram');
    });
});

describe('the screen', function () {
    it('is offered on the import screen and builds a prompt for an editor', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.form'))
            ->assertOk()
            ->assertSee(route('admin.questions.import.prompt'));

        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.prompt', [
                'count' => 8,
                'type' => 'mcq',
                'subject_id' => $this->subject->id,
                'mediums' => ['ml', 'en'],
            ]))
            ->assertOk()
            ->assertSee('Write 8 questions')
            ->assertSee('16 rows');
    });

    it('builds the table prompt when that is chosen, and refuses anything else', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.prompt', ['output' => 'table']))
            ->assertOk()
            ->assertSee('Reply with a tab-separated table and NOTHING else');

        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.prompt', ['output' => 'pdf']))
            ->assertSessionHasErrors('output');
    });

    it('renders with no parameters at all', function () {
        // The first visit is a bare link from the import screen, so every field
        // has to have a sensible default rather than 500ing on a missing one.
        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.prompt'))
            ->assertOk()
            ->assertSee('=== OUTPUT FORMAT');
    });

    it('refuses image identification - nothing can supply the picture', function () {
        $this->actingAs($this->editor)
            ->get(route('admin.questions.import.prompt', ['type' => 'image_identify']))
            ->assertSessionHasErrors('type');
    });
});
