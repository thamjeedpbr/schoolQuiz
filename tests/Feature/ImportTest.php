<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Medium;
use App\Models\District;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionGroup;
use App\Models\School;
use App\Services\Grading\OptionGrader;
use App\Services\Import\QuestionImporter;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);

    $this->csv = function (string $contents): string {
        $path = storage_path('app/'.uniqid('import_').'.csv');
        File::put($path, $contents);

        return $path;
    };
});

describe('school import', function () {
    it('imports schools and resolves geography by name or code', function () {
        $path = ($this->csv)(<<<'CSV'
        Code,Name EN,Name ML,District,Place,Pincode,Category,Management
        90001,Government HSS Aluva,ഗവൺമെന്റ് ആലുവ,Ernakulam,Aluva,683101,HSS,govt
        90002,Model HS Kollam,,KLM,Kollam,691001,HS,unaided
        CSV);

        $this->artisan('schools:import', ['file' => $path])
            ->expectsOutputToContain('2 created')
            ->assertSuccessful();

        $aluva = School::query()->where('code', '90001')->firstOrFail();

        expect($aluva->name_ml)->toBe('ഗവൺമെന്റ് ആലുവ')
            ->and($aluva->category)->toBe('HSS')
            // District and state are filled in from the sheet's district name, so
            // the denormalised columns cannot disagree with the geography chain.
            ->and($aluva->district_id)->toBe(District::query()->where('code', 'EKM')->value('id'))
            ->and($aluva->state_id)->not->toBeNull();

        // The second row matched on district CODE rather than name.
        expect(School::query()->where('code', '90002')->value('district_id'))
            ->toBe(District::query()->where('code', 'KLM')->value('id'));
    });

    it('names the row when one is wrong, and imports the rest', function () {
        $path = ($this->csv)(<<<'CSV'
        Code,Name EN,District
        90010,Good School,Ernakulam
        90011,Bad District School,Atlantis
        ,No Code School,Ernakulam
        90012,Another Good One,Kottayam
        CSV);

        $this->artisan('schools:import', ['file' => $path])
            ->expectsOutputToContain('2 created, 0 updated, 2 skipped')
            // The line numbers are what makes a 5,000-row sheet fixable.
            ->expectsOutputToContain('row 3: Unknown district: Atlantis')
            ->expectsOutputToContain('row 4: Missing school code.')
            ->assertSuccessful();

        expect(School::query()->whereIn('code', ['90010', '90012'])->count())->toBe(2);
    });

    it('updates rather than duplicates when the same file is imported again', function () {
        $first = ($this->csv)("Code,Name EN,District\n90020,Original Name,Ernakulam\n");
        $this->artisan('schools:import', ['file' => $first])->assertSuccessful();

        $corrected = ($this->csv)("Code,Name EN,District\n90020,Corrected Name,Ernakulam\n");
        $this->artisan('schools:import', ['file' => $corrected])
            ->expectsOutputToContain('0 created, 1 updated')
            ->assertSuccessful();

        expect(School::query()->where('code', '90020')->count())->toBe(1)
            ->and(School::query()->where('code', '90020')->value('name_en'))->toBe('Corrected Name');
    });
});

describe('question import', function () {
    it('imports questions with their options and answer key', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Difficulty,Question,Explanation,Option 1,Option 2,Option 3,Option 4,Correct,Exam
        ml,4,MATHS,mcq,easy,രണ്ടും രണ്ടും എത്ര?,നാല്,നാല്,മൂന്ന്,അഞ്ച്,ആറ്,1,LSS
        en,4,Mathematics,mcq,hard,What is 12 x 12?,,144,124,132,148,1,LSS
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('2 created')
            ->assertSuccessful();

        $malayalam = Question::query()->with('options')->where('medium', 'ml')->latest('id')->firstOrFail();

        expect($malayalam->body)->toBe('രണ്ടും രണ്ടും എത്ര?')
            ->and($malayalam->options)->toHaveCount(4)
            ->and($malayalam->correctOptions()->first()->body)->toBe('നാല്')
            // Imported questions must never go straight to students.
            ->and($malayalam->status)->toBe(ContentStatus::Draft);

        // Subject matched by name on one row and by code on the other.
        expect(Question::query()->where('medium', 'en')->latest('id')->first()->difficulty->value)
            ->toBe('hard');
    });

    it('parses fill-in-the-blank answers and match pairs', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Blanks,Pair 1,Pair 2
        en,5,MATHS,fill_blank,A triangle has ______ degrees.,"180, one hundred eighty",,
        en,6,BASIC_SCIENCE,match,Match the following.,,Heart | Pumps blood,Lungs | Breathing
        CSV);

        $this->artisan('questions:import', ['file' => $path])->assertSuccessful();

        $blank = Question::query()->where('type', 'fill_blank')->latest('id')->firstOrFail();
        expect($blank->payload['blanks'][0]['accepted'])->toBe(['180', 'one hundred eighty']);

        $match = Question::query()->where('type', 'match')->latest('id')->firstOrFail();
        expect($match->payload['pairs'])->toHaveCount(2)
            ->and($match->payload['pairs'][0]['left'])->toBe('Heart');
    });

    it('refuses rows the admin form would also refuse', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct
        en,4,MATHS,mcq,No correct marked,A,B,
        en,4,NOSUCH,mcq,Unknown subject,A,B,1
        en,99,MATHS,mcq,Unknown class,A,B,1
        en,4,MATHS,mcq,Only one option,A,,1
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('0 created, 0 updated, 4 skipped')
            ->expectsOutputToContain('row 2: No correct option marked')
            ->expectsOutputToContain('row 3: Unknown subject: NOSUCH.')
            ->expectsOutputToContain('row 4: Unknown class: 99.')
            ->assertSuccessful();

        expect(Question::query()->where('body', 'like', '%Unknown%')->count())->toBe(0);
    });

    it('updates rather than duplicating a re-imported question', function () {
        $row = "Medium,Class,Subject,Type,Question,Explanation,Option 1,Option 2,Correct\n"
            ."en,4,MATHS,mcq,Repeated question,%s,A,B,1\n";

        $this->artisan('questions:import', ['file' => ($this->csv)(sprintf($row, 'first note'))])
            ->assertSuccessful();
        $this->artisan('questions:import', ['file' => ($this->csv)(sprintf($row, 'corrected note'))])
            ->expectsOutputToContain('0 created, 1 updated')
            ->assertSuccessful();

        $questions = Question::query()->where('body', 'Repeated question')->get();

        expect($questions)->toHaveCount(1)
            ->and($questions->first()->explanation)->toBe('corrected note');
    });
});

describe('questions with no class', function () {
    beforeEach(function () {
        $this->csv = function (string $contents): string {
            $path = storage_path('app/'.uniqid('import_').'.csv');
            file_put_contents($path, $contents);

            return $path;
        };
    });

    it('imports a blank class as "any class"', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,difficulty,question,option_1,option_2,correct
en,,GK,mcq,easy,How many days in a leap year?,366,365,1
en,any,GK,mcq,easy,Which planet is closest to the Sun?,Mercury,Venus,1
CSV);

        $result = app(QuestionImporter::class)->import($path);

        // A blank class is a deliberate answer - the row suits every child - not
        // a line somebody forgot to fill in.
        expect($result->errors)->toBeEmpty()
            ->and($result->created)->toBe(2)
            ->and(Question::query()->whereNull('grade_id')->count())->toBe(2);
    });

    it('still reports a class that does not exist, and says how to mean "any"', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct
en,99,GK,mcq,A question,Yes,No,1
CSV);

        $result = app(QuestionImporter::class)->import($path);

        expect($result->created)->toBe(0)
            ->and(implode(' ', $result->errors))->toContain('blank for any class');
    });
});

describe('questions with more than one right answer', function () {
    it('imports a comma-separated `correct` as several correct options', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Option 3,Option 4,Correct
        en,4,MATHS,mcq,Which of these are even?,2,3,4,5,"1,3"
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('1 created')
            ->assertSuccessful();

        $question = Question::query()->with('options')->latest('id')->firstOrFail();

        expect($question->correctOptions()->pluck('body')->all())->toBe(['2', '4'])
            ->and($question->options)->toHaveCount(4);
    });

    it('scores it only when the student picks exactly the right set', function () {
        // The rule the prompt and the import screen both promise: every correct
        // option and no others. Worth a test because "picked one of the two
        // right answers" is the obvious thing to get wrong, and it would make
        // multi-answer questions quietly easier than single-answer ones.
        $question = Question::factory()->inGrade(4)->subject('MATHS')->create(['type' => 'mcq']);

        foreach ([['2', true], ['3', false], ['4', true], ['5', false]] as $i => [$body, $isCorrect]) {
            $question->options()->create(['body' => $body, 'is_correct' => $isCorrect, 'order' => $i]);
        }

        $question->load('options');
        $right = $question->options->where('is_correct', true)->pluck('id')->all();
        $wrong = $question->options->where('is_correct', false)->pluck('id')->first();

        $grader = app(OptionGrader::class);

        expect($grader->grade($question, ['option_ids' => $right])->isCorrect)->toBeTrue()
            // One of the two right answers is not the answer.
            ->and($grader->grade($question, ['option_ids' => [$right[0]]])->isCorrect)->toBeFalse()
            // Both right ones plus a wrong one is not either.
            ->and($grader->grade($question, ['option_ids' => [...$right, $wrong]])->isCorrect)->toBeFalse();
    });
});

describe('pinning imported questions to an XP level', function () {
    beforeEach(fn () => $this->seed(GamificationSeeder::class));

    it('pins a row to the level number it names, and leaves a blank one open', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Level
        en,4,MATHS,mcq,For level three only?,A,B,1,3
        en,4,MATHS,mcq,For anybody?,A,B,1,
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('2 created')
            ->assertSuccessful();

        $level = Level::query()->where('level_number', 3)->firstOrFail();

        expect(Question::query()->where('body', 'For level three only?')->value('level_id'))
            ->toBe($level->id)
            // Blank is the sheet everybody already has; those stay open to all.
            ->and(Question::query()->where('body', 'For anybody?')->value('level_id'))
            ->toBeNull();
    });

    it('rejects a level number that is not on the curve', function () {
        // Silently importing it as "any level" would serve a question meant for
        // one level to everybody - the wrong way to fail.
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Level
        en,4,MATHS,mcq,Level nine hundred?,A,B,1,900
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('No level numbered')
            ->assertSuccessful();

        expect(Question::query()->where('body', 'Level nine hundred?')->exists())->toBeFalse();
    });
});

describe('filing imported questions under a set', function () {
    it('puts a row in a named set and keeps it out of the general feed', function () {
        $group = QuestionGroup::factory()->create([
            'medium' => Medium::English,
            'name' => 'The Kingfisher',
        ]);

        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Question Group,General
        en,4,MATHS,mcq,What was it holding?,A fish,A twig,1,The Kingfisher,no
        en,4,MATHS,mcq,An ordinary question?,Yes,No,1,,
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('2 created')
            ->assertSuccessful();

        $inSet = Question::query()->where('body', 'What was it holding?')->firstOrFail();
        $ordinary = Question::query()->where('body', 'An ordinary question?')->firstOrFail();

        expect($inSet->groups()->pluck('question_groups.id')->all())->toBe([$group->id])
            ->and($inSet->is_general)->toBeFalse()
            // A blank `general` column is the sheet everybody already has, and
            // those questions must keep behaving like ordinary questions.
            ->and($ordinary->is_general)->toBeTrue()
            ->and($ordinary->groups()->count())->toBe(0);
    });

    it('rejects a set name that does not exist rather than dropping it silently', function () {
        // A comprehension question that quietly missed its passage would be
        // served on its own - the one thing the flag exists to prevent.
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Question Group
        en,4,MATHS,mcq,Whose passage?,A,B,1,No Such Set
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('No question group called')
            ->assertSuccessful();
    });

    it('refuses to file a row under a set in another medium', function () {
        QuestionGroup::factory()->create([
            'medium' => Medium::Malayalam,
            'name' => 'Malayalam Only',
        ]);

        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Question Group
        en,4,MATHS,mcq,Wrong language?,A,B,1,Malayalam Only
        CSV);

        $this->artisan('questions:import', ['file' => $path])
            ->expectsOutputToContain('No question group called')
            ->assertSuccessful();
    });
});

describe('linking the two language versions', function () {
    beforeEach(function () {
        $this->csv = function (string $contents): string {
            $path = storage_path('app/'.uniqid('import_').'.csv');
            file_put_contents($path, $contents);

            return $path;
        };
    });

    it('ties rows that share a group into one translation pair', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct,group
ml,4,GK,mcq,കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?,തിരുവനന്തപുരം,കൊച്ചി,1,KERALA-CAPITAL
en,4,GK,mcq,What is the capital of Kerala?,Thiruvananthapuram,Kochi,1,KERALA-CAPITAL
CSV);

        $result = app(QuestionImporter::class)->import($path);

        expect($result->errors)->toBeEmpty()->and($result->created)->toBe(2);

        $questions = Question::query()->whereNotNull('translation_group_id')->get();

        // One group id across both, so answering either retires the twin.
        expect($questions)->toHaveCount(2)
            ->and($questions->pluck('translation_group_id')->unique())->toHaveCount(1);
    });

    it('leaves a question with no group unlinked', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct
en,4,GK,mcq,A question with no twin,Yes,No,1
CSV);

        app(QuestionImporter::class)->import($path);

        expect(Question::query()->first()->translation_group_id)->toBeNull();
    });

    it('refuses a group holding two questions in the same language', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct,group
en,4,GK,mcq,First English question,Yes,No,1,SAME
en,4,GK,mcq,Second English question,Yes,No,1,SAME
CSV);

        $result = app(QuestionImporter::class)->import($path);

        // Two rows in one language cannot be translations of each other, and
        // linking them would retire a question the student never saw.
        expect(implode(' ', $result->errors))->toContain('same medium')
            ->and(Question::query()->whereNotNull('translation_group_id')->count())->toBe(0);
    });

    it('pairs rows that are not next to each other', function () {
        $path = ($this->csv)(<<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct,group
ml,4,GK,mcq,ആദ്യ ചോദ്യം,അതെ,അല്ല,1,PAIR
en,4,MATHS,mcq,An unrelated question,Yes,No,1,
en,4,GK,mcq,The first question,Yes,No,1,PAIR
CSV);

        $result = app(QuestionImporter::class)->import($path);

        // Linking happens after the whole sheet is read, because the twin may be
        // anywhere - a sheet sorted by subject splits every pair.
        expect($result->errors)->toBeEmpty();

        $linked = Question::query()->whereNotNull('translation_group_id')->get();

        expect($linked)->toHaveCount(2)
            ->and($linked->pluck('translation_group_id')->unique())->toHaveCount(1)
            ->and($linked->pluck('medium')->map->value->sort()->values()->all())->toBe(['en', 'ml']);
    });
});

it('makes an imported pair behave as one question in the feed', function () {
    $this->seed(ExamCategorySeeder::class);

    $csv = storage_path('app/'.uniqid('import_').'.csv');
    file_put_contents($csv, <<<'CSV'
medium,class,subject,type,question,option_1,option_2,correct,group
ml,4,GK,mcq,കേരളത്തിന്റെ തലസ്ഥാനം ഏത്?,തിരുവനന്തപുരം,കൊച്ചി,1,CAPITAL
en,4,GK,mcq,What is the capital of Kerala?,Thiruvananthapuram,Kochi,1,CAPITAL
CSV);

    app(QuestionImporter::class)->import($csv);

    // Imported questions land as unverified drafts; publish and verify them the
    // way an admin would - students are only served questions with both.
    Question::query()->update(['status' => ContentStatus::Active, 'verified_at' => now()]);

    $student = makeStudent(4, ['medium_preference' => 'ml']);
    $malayalam = Question::query()->where('medium', 'ml')->firstOrFail();

    actingAsStudent($student)->getJson('/api/v1/feed/next')->assertOk();

    actingAsStudent($student)->postJson('/api/v1/answers', [
        'question_id' => $malayalam->id,
        'answer' => ['option_ids' => [$malayalam->options()->where('is_correct', true)->value('id')]],
    ])->assertOk();

    // The whole point of the group column: switching medium must not hand the
    // child the same question a second time in the other language.
    $student->update(['medium_preference' => 'en']);
    config(['quiz.feed.revise_when_exhausted' => false]);

    expect(actingAsStudent($student->fresh())->getJson('/api/v1/feed/next'))
        ->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
});
