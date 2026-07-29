<?php

declare(strict_types=1);

use App\Models\District;
use App\Models\School;
use App\Models\SubDistrict;
use Database\Seeders\GeographySeeder;

/**
 * What a model declares in $filterable is what a list endpoint offers - nothing
 * more, nothing less. The school dropdown is the worked example.
 */
beforeEach(function () {
    $this->seed(GeographySeeder::class);

    $ekm = District::query()->where('code', 'EKM')->firstOrFail();
    $tvm = District::query()->where('code', 'TVM')->firstOrFail();

    $this->ekm = $ekm->id;

    School::factory()->in(SubDistrict::query()->where('district_id', $ekm->id)->firstOrFail())->create([
        'code' => '25001', 'name_en' => 'Government HSS Aluva',
    ]);

    School::factory()->in(SubDistrict::query()->where('district_id', $tvm->id)->firstOrFail())->create([
        'code' => '43012', 'name_en' => 'St Josephs LP School',
    ]);
});

it('accepts the flat parameters the API documents', function () {
    // The published contract is ?search= and ?district_id=, not filter[...]. A
    // mobile client should not have to learn the package's query syntax.
    $response = $this->getJson("/api/v1/catalog/schools?district_id={$this->ekm}");

    expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001']);
});

it('accepts the bracketed form too', function () {
    $response = $this->getJson("/api/v1/catalog/schools?filter[district_id]={$this->ekm}");

    expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001']);
});

it('routes a declared scope filter through the model scope', function () {
    $response = $this->getJson('/api/v1/catalog/schools?filter[search]=Aluva');

    expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001']);
});

it('rejects a filter nobody declared', function () {
    // Silently ignoring it would hand back every school and look like a match.
    expect($this->getJson('/api/v1/catalog/schools?filter[password]=x'))
        ->toBeErrorEnvelope('INVALID_QUERY');
});

it('sorts by a declared column', function () {
    $response = $this->getJson('/api/v1/catalog/schools?sort=-code');

    expect(collect($response->json('data'))->pluck('code')->all())->toBe(['43012', '25001']);
});

it('rejects a sort nobody declared', function () {
    expect($this->getJson('/api/v1/catalog/schools?sort=password'))
        ->toBeErrorEnvelope('INVALID_QUERY');
});

it('applies the declared default sort', function () {
    $response = $this->getJson('/api/v1/catalog/schools');

    // name_en ascending: Government before St Josephs.
    expect(collect($response->json('data'))->pluck('code')->all())->toBe(['25001', '43012']);
});

it('still hides what the endpoint scopes out, whatever the filter says', function () {
    School::query()->where('code', '25001')->firstOrFail()->deactivate();

    // active() is applied before the query builder and is not a filter, so no
    // amount of query string brings an inactive school back.
    $response = $this->getJson("/api/v1/catalog/schools?district_id={$this->ekm}");

    expect($response->json('data'))->toBeEmpty();
});
