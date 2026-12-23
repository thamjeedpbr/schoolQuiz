<?php

declare(strict_types=1);

use App\Enums\Difficulty;
use App\Enums\QuestionType;
use App\Enums\SubscriptionStatus;
use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\Subject;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

/*
 * Timed Quiz: administrators choose which subjects and exam categories are
 * listed, and a student narrows the run by subject, category and difficulty.
 * Question type is never a choice: every type comes mixed.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(PlanSeeder::class);

    // Class 7 on LSS, as every student is live: the questions below are class 4,
    // and a student is only ever served their own category's questions.
    $this->student = onExamCategory(makeStudent(7), 'LSS');
});

function timedQuestions(string $subject, int $grade = 4, int $count = 3, array $attributes = []): void
{
    Question::factory()->count($count)->inGrade($grade)->subject($subject)
        ->difficulty(Difficulty::Easy)->withOptions()->create($attributes);
}

function unlistSubject(string $code): void
{
    Subject::query()->where('code', $code)->update(['in_timed_quiz' => false]);
}

describe('the options', function () {
    it('lists only subjects that are ticked and have questions', function () {
        timedQuestions('MATHS');
        timedQuestions('ENGLISH');
        unlistSubject('ENGLISH');

        $response = actingAsStudent($this->student)->getJson('/api/v1/feed/timed-options')->assertOk();

        expect($response)->toBeSuccessEnvelope()
            ->and(collect($response->json('data.subjects'))->pluck('code')->all())->toBe(['MATHS']);
    });

    it('lists only categories that are ticked and have questions', function () {
        timedQuestions('MATHS', grade: 4);

        $codes = fn () => collect(actingAsStudent($this->student)
            ->getJson('/api/v1/feed/timed-options')->json('data.exam_categories'))->pluck('code')->all();

        expect($codes())->toContain('LSS')->not->toContain('USS');

        ExamCategory::query()->where('code', 'LSS')->update(['in_timed_quiz' => false]);

        expect($codes())->not->toContain('LSS');
    });

    it('offers only the difficulties the bank has, and never a question type', function () {
        timedQuestions('MATHS', attributes: ['type' => QuestionType::TrueFalse]);

        $data = actingAsStudent($this->student)->getJson('/api/v1/feed/timed-options')->json('data');

        expect($data['types'])->toBe([])
            ->and(array_column($data['difficulties'], 'value'))->toBe([Difficulty::Easy->value]);
    });

    it('is locked with the Timed Quiz itself', function () {
        subscriptionOf($this->student->account)->update([
            'status' => SubscriptionStatus::Expired, 'ends_at' => now()->subDay(), 'trial_ends_at' => now()->subDay(),
        ]);

        $response = actingAsStudent($this->student->fresh())->getJson('/api/v1/feed/timed-options');

        expect($response)->toBeErrorEnvelope('FEATURE_LOCKED');
    });
});

describe('the run', function () {
    it('mixes every question type', function () {
        timedQuestions('MATHS', count: 1, attributes: ['type' => QuestionType::Mcq]);
        timedQuestions('MATHS', count: 1, attributes: ['type' => QuestionType::TrueFalse]);
        timedQuestions('MATHS', count: 1, attributes: ['type' => QuestionType::ImageIdentify]);

        // Each serve reserves its question, so three serves empty the bank.
        $types = collect(range(1, 3))->map(fn () => actingAsStudent($this->student)
            ->getJson('/api/v1/feed/next?mode=timed')->assertOk()->json('data.0.type'));

        expect($types->all())->toEqualCanonicalizing([
            QuestionType::Mcq->value, QuestionType::TrueFalse->value, QuestionType::ImageIdentify->value,
        ]);
    });

    it('leaves out unlisted subjects when none is chosen', function () {
        timedQuestions('MATHS', count: 2);
        timedQuestions('ENGLISH', count: 12);
        unlistSubject('ENGLISH');

        $seen = collect(range(1, 2))->map(function () {
            $id = actingAsStudent($this->student)->getJson('/api/v1/feed/next?mode=timed')->assertOk()->json('data.0.id');
            $question = Question::query()->with('options')->findOrFail($id);
            actingAsStudent($this->student)->postJson('/api/v1/answers', [
                'question_id' => $id,
                'answer' => ['option_id' => $question->options->firstWhere('is_correct', true)->id],
            ])->assertOk();

            return $question->subject->code;
        });

        expect($seen->unique()->all())->toBe(['MATHS']);

        // Once those run out, revision obeys the same list.
        $next = actingAsStudent($this->student)->getJson('/api/v1/feed/next?mode=timed')->assertOk()->json('data');
        expect(collect($next)->pluck('id')->map(fn ($id) => Question::query()->find($id)->subject->code)->unique()->diff(['MATHS']))
            ->toBeEmpty();
    });

    it('still serves an unlisted subject everywhere else', function () {
        timedQuestions('ENGLISH');
        unlistSubject('ENGLISH');

        expect(actingAsStudent($this->student)->getJson('/api/v1/feed/next')->json('data'))->not->toBeEmpty();
    });

    it('refuses an unlisted subject or category by name', function () {
        unlistSubject('ENGLISH');
        ExamCategory::query()->where('code', 'LSS')->update(['in_timed_quiz' => false]);

        $subject = Subject::query()->where('code', 'ENGLISH')->value('id');
        $category = ExamCategory::query()->where('code', 'LSS')->value('id');

        actingAsStudent($this->student)->getJson("/api/v1/feed/next?mode=timed&subject_id={$subject}")->assertStatus(422);
        actingAsStudent($this->student)->getJson("/api/v1/feed/next?mode=timed&exam_category_id={$category}")->assertStatus(422);
    });

    it('narrows by exam category', function () {
        timedQuestions('MATHS', grade: 4, count: 1);
        timedQuestions('MATHS', grade: 7, count: 12);

        $lss = ExamCategory::query()->where('code', 'LSS')->value('id');
        $id = actingAsStudent($this->student)
            ->getJson("/api/v1/feed/next?mode=timed&exam_category_id={$lss}")->assertOk()->json('data.0.id');

        expect(Question::query()->find($id)->grade->number)->toBe(4);
    });

    it('narrows by a difficulty above the band the student is on', function () {
        timedQuestions('MATHS', count: 12);
        $hard = Question::factory()->inGrade(4)->subject('MATHS')->difficulty(Difficulty::Hard)->withOptions()->create();

        $response = actingAsStudent($this->student)
            ->getJson('/api/v1/feed/next?mode=timed&difficulty='.Difficulty::Hard->value)->assertOk();

        expect($response->json('data.0.id'))->toBe($hard->id);
    });

    it('never serves questions from a class above the student', function () {
        $student = makeStudent(3);
        timedQuestions('MATHS', grade: 4);

        $lss = ExamCategory::query()->where('code', 'LSS')->value('id');

        expect(actingAsStudent($student)->getJson("/api/v1/feed/next?mode=timed&exam_category_id={$lss}")->json('data'))
            ->toBeEmpty();
    });

    it('takes the extra filters in a timed run only', function () {
        actingAsStudent($this->student)->getJson('/api/v1/feed/next?difficulty='.Difficulty::Easy->value)->assertStatus(422);
        actingAsStudent($this->student)->getJson('/api/v1/feed/next?mode=random&difficulty='.Difficulty::Easy->value)->assertStatus(422);
    });

    it('keeps the answers out of a filtered timed question', function () {
        timedQuestions('MATHS');

        $body = actingAsStudent($this->student)
            ->getJson('/api/v1/feed/next?mode=timed&difficulty='.Difficulty::Easy->value)->assertOk()->getContent();

        expect($body)->not->toContain('is_correct')->not->toContain('explanation');
    });
});
