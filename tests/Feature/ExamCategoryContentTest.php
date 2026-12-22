<?php

declare(strict_types=1);

use App\Models\Banner;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use App\Models\User;
use App\Services\Levels\LevelLadder;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\File;

/*
 * Each exam category has its own subjects, level ladder (the journey) and home
 * banners (docs/exam-tracks-plan.md, Phase 3), and nothing is saved across them.
 *
 * The test seed keeps the real class map: class 4 is LSS, class 7 is USS. Seeded
 * subjects and levels have no category, which is the default category - LSS.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);

    $this->uss = (int) ExamCategory::query()->where('code', 'USS')->value('id');
});

/** A USS ladder of two levels, so a USS student has a journey of their own. */
function ussLevels(int $ussId): void
{
    Level::query()->create(['exam_category_id' => $ussId, 'level_number' => 1, 'xp_required' => 0, 'title' => ['en' => 'USS Starter', 'ml' => 'USS 1']]);
    Level::query()->create(['exam_category_id' => $ussId, 'level_number' => 2, 'xp_required' => 40, 'title' => ['en' => 'USS Climber', 'ml' => 'USS 2']]);
}

it('lets two categories each have a subject with the same code and a level with the same number', function () {
    Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'MATHS', 'name' => ['en' => 'Maths (USS)', 'ml' => 'ഗണിതം']]);
    ussLevels($this->uss);

    expect(Subject::query()->where('code', 'MATHS')->count())->toBe(2)
        ->and(Level::query()->where('level_number', 1)->count())->toBe(2);
});

it('shows each student the journey of their own category only', function () {
    ussLevels($this->uss);

    $lss = actingAsStudent(makeStudent(4))->getJson('/api/v1/me/journey')->assertOk();
    $uss = actingAsStudent(makeStudent(7))->getJson('/api/v1/me/journey')->assertOk();

    expect($uss->json('data.levels.*.title'))->toBe(['USS Starter', 'USS Climber', null, null])   // then the unnamed ones ahead
        ->and($uss->json('data.level.title'))->toBe('USS Starter')
        ->and(count($lss->json('data.levels')))->toBe(Level::query()->whereNull('exam_category_id')->count())
        ->and($lss->json('data.levels.*.title'))->not->toContain('USS Starter');
});

it('reads a level from the student\'s own category\'s ladder', function () {
    ussLevels($this->uss);

    // 40 XP is level 2 on the USS ladder; on LSS's it is still level 1.
    expect(LevelLadder::for($this->uss)->levelFor(40))->toBe(2)
        ->and(LevelLadder::for(null)->levelFor(40))->toBe(1);
});

it('lists only the student\'s own category\'s subjects', function () {
    $ussMaths = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'USS_MATHS', 'name' => ['en' => 'USS Maths', 'ml' => 'ഗണിതം']]);

    Question::factory()->inGrade(6)->inExamCategory('USS')->withOptions()->create(['subject_id' => $ussMaths->id, 'medium' => null]);
    questionIn('MATHS', 3);

    $codes = fn (int $class) => collect(actingAsStudent(makeStudent($class))->getJson('/api/v1/catalog/subjects')->json('data'))->pluck('code')->all();

    expect($codes(7))->toBe(['USS_MATHS'])
        ->and($codes(4))->toBe(['MATHS']);
});

it('shows each category its own banners', function () {
    Banner::factory()->create(['title' => ['en' => 'LSS banner', 'ml' => 'LSS']]);
    Banner::factory()->create(['exam_category_id' => $this->uss, 'title' => ['en' => 'USS banner', 'ml' => 'USS']]);

    $titles = fn ($response) => $response->assertOk()->json('data.*.title');

    $lss = (int) ExamCategory::query()->where('code', 'LSS')->value('id');

    // Before sign-in: the category asked for, or else the default one.
    expect($titles($this->getJson("/api/v1/banners?exam_category_id={$this->uss}")))->toBe(['USS banner'])
        ->and($titles($this->getJson('/api/v1/banners')))->toBe(['LSS banner'])
        // Signed in: the student's own category, whatever the query string says.
        ->and($titles(actingAsStudent(makeStudent(7))->getJson("/api/v1/banners?exam_category_id={$lss}")))->toBe(['USS banner']);
});

it('refuses to save a question under another category\'s subject or level', function () {
    $admin = User::factory()->admin()->create();
    ussLevels($this->uss);

    $payload = [
        'medium' => 'en',
        'grade_id' => Grade::query()->where('number', 6)->value('id'),
        'exam_category_id' => $this->uss,
        // MATHS and level 1 below are LSS's.
        'subject_id' => Subject::query()->where('code', 'MATHS')->value('id'),
        'level_id' => Level::query()->whereNull('exam_category_id')->where('level_number', 1)->value('id'),
        'type' => 'mcq',
        'difficulty' => 'easy',
        'status' => 'draft',
        'body' => 'Which is larger?',
        'options' => [
            ['body' => '7', 'is_correct' => '1', 'order' => 0],
            ['body' => '3', 'is_correct' => '0', 'order' => 1],
        ],
    ];

    $this->actingAs($admin)->post(route('admin.questions.store'), $payload)
        ->assertSessionHasErrors(['subject_id', 'level_id']);

    expect(Question::query()->count())->toBe(0);

    // The same question under a USS subject and a USS level saves.
    $ussMaths = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'MATHS', 'name' => ['en' => 'Maths', 'ml' => 'ഗണിതം']]);

    $this->actingAs($admin)->post(route('admin.questions.store'), [
        ...$payload,
        'subject_id' => $ussMaths->id,
        'level_id' => Level::query()->where('exam_category_id', $this->uss)->where('level_number', 1)->value('id'),
    ])->assertSessionHasNoErrors();

    expect(Question::query()->sole()->subject_id)->toBe($ussMaths->id);
});

describe('importing', function () {
    beforeEach(function () {
        $this->csv = function (string $contents): string {
            $path = storage_path('app/'.uniqid('import_').'.csv');
            File::put($path, $contents);

            return $path;
        };
    });

    it('files a row under the subject and level of its own category', function () {
        $ussMaths = Subject::query()->create(['exam_category_id' => $this->uss, 'code' => 'MATHS', 'name' => ['en' => 'Maths', 'ml' => 'ഗണിതം']]);
        ussLevels($this->uss);

        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Level,Exam
        en,6,MATHS,mcq,A USS question?,A,B,1,2,USS
        en,4,MATHS,mcq,An LSS question?,A,B,1,2,
        CSV);

        $this->artisan('questions:import', ['file' => $path])->expectsOutputToContain('2 created')->assertSuccessful();

        $uss = Question::query()->where('body', 'A USS question?')->sole();
        $lss = Question::query()->where('body', 'An LSS question?')->sole();

        expect($uss->subject_id)->toBe($ussMaths->id)
            ->and($uss->level_id)->toBe(Level::query()->where('exam_category_id', $this->uss)->where('level_number', 2)->value('id'))
            ->and($lss->subject_id)->toBe(Subject::query()->whereNull('exam_category_id')->where('code', 'MATHS')->value('id'))
            ->and($lss->level_id)->toBe(Level::query()->whereNull('exam_category_id')->where('level_number', 2)->value('id'));
    });

    it('rejects an exam category it does not know rather than filing the row as the default', function () {
        $path = ($this->csv)(<<<'CSV'
        Medium,Class,Subject,Type,Question,Option 1,Option 2,Correct,Exam
        en,4,MATHS,mcq,Misspelt exam?,A,B,1,PCS
        CSV);

        $this->artisan('questions:import', ['file' => $path])->expectsOutputToContain('Unknown exam category');

        expect(Question::query()->count())->toBe(0);
    });
});

it('follows a reordering of the categories straight away', function () {
    $lss = (int) ExamCategory::query()->where('code', 'LSS')->value('id');

    expect(ExamCategory::defaultId())->toBe($lss);

    // Remembered for the request, but forgotten the moment a category is saved.
    ExamCategory::query()->findOrFail($this->uss)->update(['order' => 0]);

    expect(ExamCategory::defaultId())->toBe($this->uss);
});
