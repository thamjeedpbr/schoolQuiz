<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Medium;
use App\Enums\QuestionStateStatus;
use App\Enums\SubscriptionStatus;
use App\Models\District;
use App\Models\Level;
use App\Models\Question;
use App\Models\School;
use App\Models\SubDistrict;
use App\Models\Subject;
use App\Models\UserQuestionState;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\PlanSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;

beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
});

it('lists all ten classes', function () {
    $response = $this->getJson('/api/v1/catalog/grades');

    $response->assertOk();
    expect(collect($response->json('data'))->pluck('number')->all())
        ->toBe([1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
});

it('cascades states to districts to sub-districts', function () {
    $stateId = $this->getJson('/api/v1/catalog/states')->json('data.0.id');

    $districts = $this->getJson("/api/v1/catalog/districts?state_id={$stateId}");
    expect($districts->json('data'))->toHaveCount(14);

    $districtId = collect($districts->json('data'))->firstWhere('code', 'EKM')['id'];

    $subDistricts = $this->getJson("/api/v1/catalog/sub-districts?district_id={$districtId}");
    expect($subDistricts->json('data'))->not->toBeEmpty();
});

it('gives a student the subjects for their class and every class below it', function () {
    // EVS is written for class 3; Basic Science for class 5.
    questionIn('EVS', 3);
    questionIn('BASIC_SCIENCE', 5);

    $classThree = makeStudent(3);
    // On the same exam category as the class-3 child: lower classes are only
    // offered within a category.
    $classSix = onExamCategory(makeStudent(6), 'LSS');

    $forClassThree = collect(
        actingAsStudent($classThree)->getJson('/api/v1/catalog/subjects')->json('data')
    )->pluck('code');

    $forClassSix = collect(
        actingAsStudent($classSix)->getJson('/api/v1/catalog/subjects')->json('data')
    )->pluck('code');

    expect($forClassThree)->toContain('EVS')
        ->and($forClassThree)->not->toContain('BASIC_SCIENCE')
        // A class-6 student still gets the lower-class subjects for revision.
        ->and($forClassSix)->toContain('EVS')
        ->and($forClassSix)->toContain('BASIC_SCIENCE');
});

it('lists only subjects that have a question the student can be served', function () {
    questionIn('MATHS', 4);
    // Nothing a class-4 Malayalam child can be served: a class above, the
    // other medium, a draft, a group-only question, and a premium one.
    questionIn('EVS', 5);
    Question::factory()->subject('ENGLISH')->inGrade(4)->withOptions()
        ->create(['medium' => Medium::English]);
    Question::factory()->subject('BASIC_SCIENCE')->inGrade(4)->withOptions()
        ->create(['medium' => null, 'status' => ContentStatus::Draft]);
    Question::factory()->subject('SOCIAL_SCIENCE')->inGrade(4)->withOptions()
        ->create(['medium' => null, 'is_general' => false]);

    $student = makeStudent(4, ['medium_preference' => 'ml']);

    $codes = collect(actingAsStudent($student)->getJson('/api/v1/catalog/subjects')->json('data'))->pluck('code');

    expect($codes->all())->toBe(['MATHS']);
});

it('shows a new subject as soon as it has a question, with no class linked to it', function () {
    // Created the way the admin panel creates one: no grade_subject rows.
    $subject = Subject::query()->create([
        'code' => 'ROBOTICS', 'name' => ['ml' => 'റോബോട്ടിക്സ്', 'en' => 'Robotics'], 'is_active' => true,
    ]);

    $student = makeStudent(4);
    $list = fn () => collect(actingAsStudent($student)->getJson('/api/v1/catalog/subjects')->json('data'))->pluck('code');

    expect($list())->not->toContain('ROBOTICS');

    questionIn('ROBOTICS', null);

    expect($list())->toContain('ROBOTICS');
});

it('keeps listing a subject once every question in it is answered correctly', function () {
    $question = questionIn('MATHS', 4);
    $student = makeStudent(4);

    UserQuestionState::query()->create([
        'student_id' => $student->id,
        'question_id' => $question->id,
        'status' => QuestionStateStatus::Correct,
    ]);

    $codes = collect(actingAsStudent($student)->getJson('/api/v1/catalog/subjects')->json('data'))->pluck('code');

    expect($codes)->toContain('MATHS');
});

it('lists a subject pinned to one level only while the student is on that level', function () {
    $this->seed(GamificationSeeder::class);
    $levelTwo = Level::query()->where('level_number', 2)->firstOrFail();

    questionIn('MATHS', 4);
    $pinned = questionIn('EVS', 4);
    $pinned->update(['level_id' => $levelTwo->id]);
    Subject::query()->whereIn('code', ['MATHS', 'EVS'])->update(['in_timed_quiz' => true]);

    $student = makeStudent(4);
    $codes = function (int $level, string $path, string $key) use ($student): array {
        $student->forceFill(['level' => $level])->save();

        return collect(actingAsStudent($student->fresh())->getJson("/api/v1/{$path}")->assertOk()->json($key))
            ->pluck('code')->sort()->values()->all();
    };

    foreach ([['catalog/subjects', 'data'], ['feed/timed-options', 'data.subjects']] as [$path, $key]) {
        expect($codes(1, $path, $key))->toBe(['MATHS'])
            ->and($codes(2, $path, $key))->toBe(['EVS', 'MATHS'])
            ->and($codes(3, $path, $key))->toBe(['MATHS']);
    }

    // Answered already, but still theirs to revise on this level: stays listed.
    UserQuestionState::query()->create([
        'student_id' => $student->id,
        'question_id' => $pinned->id,
        'status' => QuestionStateStatus::Correct,
    ]);

    expect($codes(2, 'catalog/subjects', 'data'))->toBe(['EVS', 'MATHS']);
});

it('hides a subject whose only questions are premium from a plan without premium', function () {
    $this->seed(PlanSeeder::class);
    questionIn('MATHS', 4)->forceFill(['is_premium' => true])->save();

    $student = makeStudent(4);
    $codes = fn () => collect(actingAsStudent($student)->getJson('/api/v1/catalog/subjects')->json('data'))->pluck('code');

    expect($codes())->toContain('MATHS');

    subscriptionOf($student->account)->forceFill([
        'status' => SubscriptionStatus::Expired,
        'ends_at' => now()->subDay(),
    ])->save();

    expect($codes())->not->toContain('MATHS');
});

describe('school dropdown', function () {
    beforeEach(function () {
        $ekm = District::query()->where('code', 'EKM')->first();
        $this->ekmSub = SubDistrict::query()->where('district_id', $ekm->id)->first();

        $tvm = District::query()->where('code', 'TVM')->first();
        $this->tvmSub = SubDistrict::query()->where('district_id', $tvm->id)->first();

        School::factory()->in($this->ekmSub)->create([
            'code' => '25001',
            'name_en' => 'Government HSS Aluva',
            'name_ml' => 'ഗവൺമെന്റ് എച്ച്എസ്എസ് ആലുവ',
        ]);

        School::factory()->in($this->tvmSub)->create([
            'code' => '43012',
            'name_en' => 'St Josephs LP School',
            'name_ml' => 'സെന്റ് ജോസഫ്സ് എൽപി സ്കൂൾ',
        ]);
    });

    it('is paginated with a stable meta shape', function () {
        $response = $this->getJson('/api/v1/catalog/schools');

        $response->assertOk();
        expect($response)->toBePaginatedEnvelope();
    });

    it('searches by english name', function () {
        $response = $this->getJson('/api/v1/catalog/schools?search=Aluva');

        expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001']);
    });

    it('searches by malayalam name', function () {
        $response = $this->getJson('/api/v1/catalog/schools?search=ജോസഫ്സ്');

        expect(collect($response->json('data'))->pluck('code')->all())->toBe(['43012']);
    });

    it('searches by school code', function () {
        $response = $this->getJson('/api/v1/catalog/schools?search=43012');

        expect(collect($response->json('data'))->pluck('code')->all())->toBe(['43012']);
    });

    it('filters by district', function () {
        $ekm = District::query()->where('code', 'EKM')->value('id');

        $response = $this->getJson("/api/v1/catalog/schools?district_id={$ekm}");

        expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001']);
    });

    it('hides inactive schools', function () {
        School::query()->where('code', '25001')->first()->deactivate();

        $response = $this->getJson('/api/v1/catalog/schools?search=Aluva');

        expect($response->json('data'))->toBeEmpty();
    });
});
