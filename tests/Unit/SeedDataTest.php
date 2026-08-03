<?php

declare(strict_types=1);

use Database\Seeders\GeographySeeder;

/**
 * The two Kerala CSVs under `database/data` are the only seed data the app cannot
 * regenerate from code, and they are rebuilt by scraping a government site - so
 * they are checked here rather than trusted. A bad row would otherwise surface as
 * a truncated column or a silently unattached school long after seeding.
 *
 * No database: this is about the files holding together.
 */
function seedRows(string $file): array
{
    return iterator_to_array(GeographySeeder::read(database_path("data/{$file}")), false);
}

it('has a sub-district file whose codes are unique and belong to real districts', function (): void {
    $districts = ['TVM', 'KLM', 'PTA', 'ALP', 'KTM', 'IDK', 'EKM', 'TSR', 'PKD', 'MLP', 'KKD', 'WYD', 'KNR', 'KSD'];
    $rows = seedRows('kerala-sub-districts.csv');

    expect($rows)->toHaveCount(248);

    $codes = array_column($rows, 'code');
    expect(array_unique($codes))->toHaveCount(count($codes));

    foreach ($rows as $row) {
        expect($districts)->toContain($row['district_code'])
            ->and($row['name'])->not->toBe('')
            // `code` is varchar(20), `name_en` varchar(150).
            ->and(mb_strlen($row['code']))->toBeLessThanOrEqual(20)
            ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(150)
            // The code carries its district, which is what the seeder matches on.
            ->and($row['code'])->toStartWith($row['district_code'].'-')
            ->and($row['type'])->toBeIn(['block', 'municipality', 'corporation']);
    }
});

/**
 * Two names in one district must not collide, or a parent picking "Kottayam" in
 * the school filter cannot tell which one they chose.
 */
it('has no two sub-districts sharing a name within a district', function (): void {
    $seen = [];

    foreach (seedRows('kerala-sub-districts.csv') as $row) {
        $key = $row['district_code'].'|'.$row['name'];

        expect($seen)->not->toHaveKey($key);

        $seen[$key] = true;
    }
});

it('has a school file that fits the schools table', function (): void {
    $rows = seedRows('kerala-schools.csv');

    expect($rows)->toHaveCount(12760);

    $codes = array_column($rows, 'code');
    expect(array_unique($codes))->toHaveCount(count($codes));

    foreach ($rows as $row) {
        expect($row['name'])->not->toBe('')
            ->and(mb_strlen($row['code']))->toBeLessThanOrEqual(20)
            ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(255)
            ->and(mb_strlen($row['place']))->toBeLessThanOrEqual(150)
            ->and(mb_strlen($row['phone']))->toBeLessThanOrEqual(100)
            // Both are enums - anything else is rejected by MySQL, not coerced.
            ->and($row['category'])->toBeIn(['LP', 'UP', 'HS', 'HSS'])
            ->and($row['management'])->toBeIn(['govt', 'aided', 'unaided', 'cbse', 'others']);
    }
});

/**
 * A school whose sub-district sits in another district would put its students on
 * the wrong board, and the seeder resolves the two columns independently - it
 * would not notice.
 */
it('never points a school at a sub-district in another district', function (): void {
    $subDistricts = [];

    foreach (seedRows('kerala-sub-districts.csv') as $row) {
        $subDistricts[$row['code']] = $row['district_code'];
    }

    $orphans = 0;

    foreach (seedRows('kerala-schools.csv') as $row) {
        if ($row['sub_district_code'] === '') {
            $orphans++;

            continue;
        }

        expect($subDistricts)->toHaveKey($row['sub_district_code']);
        expect($subDistricts[$row['sub_district_code']])->toBe($row['district_code']);
    }

    // Two schools have neither a block nor a local body in the source. Pinned so
    // that a rebuild losing thousands of them cannot pass quietly.
    expect($orphans)->toBe(2);
});
