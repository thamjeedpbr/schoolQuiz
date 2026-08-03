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

    expect($rows)->toHaveCount(163);

    $codes = array_column($rows, 'code');
    expect(array_unique($codes))->toHaveCount(count($codes));

    foreach ($rows as $row) {
        expect($districts)->toContain($row['district_code'])
            ->and($row['name'])->not->toBe('')
            // `code` is varchar(20), `name_en` varchar(150).
            ->and(mb_strlen($row['code']))->toBeLessThanOrEqual(20)
            ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(150)
            // The code carries its district, which is what the seeder matches on.
            ->and($row['code'])->toStartWith($row['district_code'].'-');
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

    // Sametham lists this one school's local body cell blank, unlike every other
    // row. Pinned by code so a rebuild losing more than this one cannot pass quietly.
    $missingLocalBody = 0;

    foreach ($rows as $row) {
        expect($row['name'])->not->toBe('')
            ->and(mb_strlen($row['code']))->toBeLessThanOrEqual(20)
            ->and(mb_strlen($row['name']))->toBeLessThanOrEqual(255)
            ->and(mb_strlen($row['place']))->toBeLessThanOrEqual(150)
            ->and(mb_strlen($row['phone']))->toBeLessThanOrEqual(100)
            ->and(mb_strlen($row['assembly_constituency']))->toBeLessThanOrEqual(100)
            ->and(mb_strlen($row['parliament_constituency']))->toBeLessThanOrEqual(100)
            // Both are enums - anything else is rejected by MySQL, not coerced.
            ->and($row['category'])->toBeIn(['LP', 'UP', 'HS', 'HSS'])
            ->and($row['management'])->toBeIn(['govt', 'aided', 'unaided', 'cbse', 'others'])
            // A school cannot teach class 0 or teach up before it teaches down.
            ->and((int) $row['class_from'])->toBeGreaterThanOrEqual(1)
            ->and((int) $row['class_to'])->toBeGreaterThanOrEqual((int) $row['class_from']);

        if ($row['local_body_type'] === '') {
            expect($row['code'])->toBe('28209');
            $missingLocalBody++;
        } else {
            expect($row['local_body_type'])->toBeIn(['panchayat', 'municipality', 'corporation']);
        }

        if ($row['latitude'] !== '') {
            // Kerala sits roughly 8.2-12.8 N, 74.8-77.4 E - a coordinate outside
            // that box is a parsing mistake, not a real school.
            expect((float) $row['latitude'])->toBeGreaterThan(8.0)->toBeLessThan(13.0)
                ->and((float) $row['longitude'])->toBeGreaterThan(74.0)->toBeLessThan(78.0);
        }
    }

    expect($missingLocalBody)->toBe(1);
});

/**
 * A school whose sub-district sits in another district would put its students on
 * the wrong board, and the seeder resolves the two columns independently - it
 * would not notice.
 */
it('places every school in a sub-district belonging to its own district', function (): void {
    $subDistricts = [];

    foreach (seedRows('kerala-sub-districts.csv') as $row) {
        $subDistricts[$row['code']] = $row['district_code'];
    }

    // Sametham's own two views disagree for this one school: the revenue-district
    // page lists it under Pathanamthitta, but its AEO office is Sasthamcotta,
    // Kollam - a genuine border quirk in the source, not a parsing bug. Pinned by
    // code so a rebuild losing more than this one cannot pass quietly.
    $mismatched = 0;

    foreach (seedRows('kerala-schools.csv') as $row) {
        // Every school was placed by walking district -> sub-district -> school on
        // the source site itself, so there is no "not in the list" case to allow.
        expect($row['sub_district_code'])->not->toBe('');
        expect($subDistricts)->toHaveKey($row['sub_district_code']);

        if ($subDistricts[$row['sub_district_code']] !== $row['district_code']) {
            expect($row['code'])->toBe('39548');
            $mismatched++;
        }
    }

    expect($mismatched)->toBe(1);
});
