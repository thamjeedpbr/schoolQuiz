<?php

declare(strict_types=1);

use App\Actions\ResyncExamCategories;
use App\Models\ExamCategory;
use App\Models\Grade;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

it('derives a category from the class the student is in', function (int $classNumber, string $expected) {
    $user = makeStudent($classNumber);

    expect($user->examCategory->code)->toBe($expected);
})->with([
    'class 1 -> LSS' => [1, 'LSS'],
    'class 4 -> LSS' => [4, 'LSS'],
    'class 5 -> USS' => [5, 'USS'],
    'class 7 -> USS' => [7, 'USS'],
    'class 8 -> NMMS' => [8, 'NMMS'],
    'class 10 -> NMMS' => [10, 'NMMS'],
]);

it('moves a student to the next category when their class changes', function () {
    $user = makeStudent(4);

    expect($user->examCategory->code)->toBe('LSS');

    $user->update(['grade_id' => Grade::query()->where('number', 5)->value('id')]);

    expect($user->fresh()->examCategory->code)->toBe('USS');
});

it('leaves a deliberate category override alone when the class changes', function () {
    $user = makeStudent(4);

    // An override is always explicit: the id and the lock are set together, never
    // inferred from the write.
    $uss = ExamCategory::query()->where('code', 'USS')->first();
    $user->update(['exam_category_id' => $uss->id, 'exam_category_locked' => true]);

    $user->update(['grade_id' => Grade::query()->where('number', 3)->value('id')]);

    expect($user->fresh()->examCategory->code)->toBe('USS');
});

it('keeps the category matching the class while it is unlocked', function () {
    $user = makeStudent(4);

    // Writing a category without the lock does not stick - the class still rules.
    $nmms = ExamCategory::query()->where('code', 'NMMS')->first();
    $user->update(['exam_category_id' => $nmms->id]);

    expect($user->fresh()->examCategory->code)->toBe('LSS');
});

it('resolves overlapping categories by priority order', function () {
    $classFour = Grade::query()->where('number', 4)->first();

    // A second category also claiming class 4, but at a lower priority.
    $extra = ExamCategory::query()->create([
        'code' => 'EXTRA',
        'name' => ['en' => 'Extra', 'ml' => 'എക്സ്ട്രാ'],
        'order' => 99,
        'is_active' => true,
    ]);
    $extra->grades()->attach($classFour->id);

    expect(ExamCategory::forGrade($classFour->id)->code)->toBe('LSS');

    // Give the new category the higher priority and it wins instead.
    $extra->update(['order' => 0]);

    expect(ExamCategory::forGrade($classFour->id)->code)->toBe('EXTRA');
});

it('ignores inactive categories when deriving', function () {
    ExamCategory::query()->where('code', 'LSS')->first()->deactivate();

    $user = makeStudent(4);

    expect($user->exam_category_id)->toBeNull();
});

it('lists categories with the classes that define them', function () {
    $response = $this->getJson('/api/v1/catalog/exam-categories', ['Accept-Language' => 'ml']);

    $response->assertOk();
    expect($response)->toBeSuccessEnvelope();

    $lss = collect($response->json('data'))->firstWhere('code', 'LSS');

    expect($lss['name'])->toBe('എൽ.എസ്.എസ്')
        ->and(collect($lss['grades'])->pluck('number')->all())->toBe([1, 2, 3, 4]);

    // Same endpoint, English client.
    $english = $this->getJson('/api/v1/catalog/exam-categories', ['Accept-Language' => 'en']);

    expect(collect($english->json('data'))->firstWhere('code', 'LSS')['name'])->toBe('LSS');
});

it('lists both published and unpublished categories, but marks which is which', function () {
    // Unpublished is not the same as inactive: USS still has content and still
    // derives for a class-5 student, it just is not offered on the sign-up form.
    $response = $this->getJson('/api/v1/catalog/exam-categories');

    $response->assertOk();
    $byCode = collect($response->json('data'))->keyBy('code');

    expect($byCode['LSS']['is_published'])->toBeTrue()
        ->and($byCode['USS']['is_published'])->toBeFalse()
        ->and($byCode['NMMS']['is_published'])->toBeFalse();

    $user = makeStudent(5);
    expect($user->examCategory->code)->toBe('USS');
});

it('labels the interface by the device language, not the child medium', function () {
    questionIn('MATHS');
    $user = makeStudent(4, ['medium_preference' => 'ml']);

    // The medium picks the question bank; the device picks the chrome. Keeping
    // them separate is what stops switching child re-labelling the whole app.
    $response = actingAsStudent($user)
        ->getJson('/api/v1/catalog/subjects', ['Accept-Language' => 'en-US,en;q=0.9']);

    expect(collect($response->json('data'))->firstWhere('code', 'MATHS')['name'])
        ->toBe('Mathematics');
});

it('creates a category from data alone, with no code change', function () {
    // Proves the pattern is configurable: a new exam covering classes 9-10.
    $category = ExamCategory::query()->create([
        'code' => 'STATE_TALENT',
        'name' => ['en' => 'State Talent Search', 'ml' => 'സ്റ്റേറ്റ് ടാലന്റ്'],
        'order' => 0,
        'is_active' => true,
    ]);

    $category->grades()->sync(
        Grade::query()->whereIn('number', [9, 10])->pluck('id'),
    );

    $user = makeStudent(9);

    expect($user->examCategory->code)->toBe('STATE_TALENT');
});

/*
|------------------------------------------------------------------------------
| Keeping the mapping true without paying for it on every write
|------------------------------------------------------------------------------
| The observer used to re-derive the category on EVERY save of a student. It now
| does so only when the answer can differ, and the ExamCategory screen re-syncs
| the classes it changed. These tests hold both halves of that bargain.
*/
describe('re-deriving the category', function () {
    it('does not look the mapping up again when nothing relevant changed', function () {
        $student = makeStudent(4);

        expect($student->exam_category_id)->not->toBeNull();

        DB::flushQueryLog();
        DB::enableQueryLog();

        // The shape of a save on the answer path: counters, nothing structural.
        $student->forceFill(['points_total' => 10])->save();

        $lookups = collect(DB::getQueryLog())
            ->filter(fn (array $entry): bool => str_contains($entry['query'], 'exam_category_grade'))
            ->count();

        DB::disableQueryLog();

        expect($lookups)->toBe(0);
    });

    it('still re-derives when the class changes', function () {
        $student = makeStudent(4);
        $before = $student->exam_category_id;

        $seven = Grade::query()->where('number', 7)->firstOrFail();
        $student->forceFill(['grade_id' => $seven->id])->save();

        expect($student->fresh()->exam_category_id)->not->toBe($before)->not->toBeNull();
    });

    it('re-derives when a lock is released', function () {
        $student = makeStudent(4);
        $other = ExamCategory::query()->where('id', '!=', $student->exam_category_id)->firstOrFail();

        $student->forceFill(['exam_category_id' => $other->id, 'exam_category_locked' => true])->save();
        expect($student->fresh()->exam_category_id)->toBe($other->id);

        $student->forceFill(['exam_category_locked' => false])->save();

        expect($student->fresh()->exam_category_id)->not->toBe($other->id);
    });

    it('moves students when an administrator re-ticks the classes', function () {
        $student = makeStudent(4);
        $lss = ExamCategory::query()->findOrFail($student->exam_category_id);

        // Class 4 no longer belongs to the category it was on.
        $lss->grades()->detach(Grade::query()->where('number', 4)->value('id'));

        expect(app(ResyncExamCategories::class)(null))->toBeGreaterThan(0)
            ->and($student->fresh()->exam_category_id)->not->toBe($lss->id);
    });

    it('leaves a locked student where somebody put them', function () {
        $student = makeStudent(4);
        $other = ExamCategory::query()->where('id', '!=', $student->exam_category_id)->firstOrFail();

        $student->forceFill(['exam_category_id' => $other->id, 'exam_category_locked' => true])->save();

        app(ResyncExamCategories::class)(null);

        expect($student->fresh()->exam_category_id)->toBe($other->id);
    });
});
