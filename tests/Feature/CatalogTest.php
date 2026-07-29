<?php

declare(strict_types=1);

use App\Models\District;
use App\Models\School;
use App\Models\SubDistrict;
use App\Models\User;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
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
    // EVS stops after class 4; Basic Science starts at class 5.
    $classThree = User::factory()->student()->inGrade(3)->create();
    $classSix = User::factory()->student()->inGrade(6)->create();

    $forClassThree = collect(
        $this->actingAs($classThree)->getJson('/api/v1/catalog/subjects')->json('data')
    )->pluck('code');

    $forClassSix = collect(
        $this->actingAs($classSix)->getJson('/api/v1/catalog/subjects')->json('data')
    )->pluck('code');

    expect($forClassThree)->toContain('EVS')
        ->and($forClassThree)->not->toContain('BASIC_SCIENCE')
        // A class-6 student still gets the lower-class subjects for revision.
        ->and($forClassSix)->toContain('EVS')
        ->and($forClassSix)->toContain('BASIC_SCIENCE');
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
