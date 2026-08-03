<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\District;
use App\Models\School;
use App\Models\SubDistrict;
use Illuminate\Database\Seeder;

/**
 * Every school in Kerala - 12,760 of them, from KITE's Sametham directory.
 *
 * This is the real master list, so a parent registering their child finds their
 * school by name instead of typing it into `school_name_other` and dropping out
 * of three of the seven ranking scopes.
 *
 * Deliberately separate from {@see GeographySeeder}: most of the feature suite
 * seeds the geography in its beforeEach and would grind to a halt carrying twelve
 * thousand schools it never looks at. Tests that need a school make one with
 * `School::factory()`.
 *
 * The same rows can also be loaded from a spreadsheet with `php artisan
 * schools:import`, which is how the list is kept up to date once the app is live.
 * See `database/data/README.md` for where the CSV comes from and how to rebuild it.
 */
final class SchoolSeeder extends Seeder
{
    /** Rows per INSERT. Large enough to be quick, small enough to stay inside max_allowed_packet. */
    private const CHUNK = 500;

    public function run(): void
    {
        /** @var array<string, int> $districts */
        $districts = District::query()->pluck('id', 'code')->all();

        if ($districts === []) {
            $this->call(GeographySeeder::class);

            /** @var array<string, int> $districts */
            $districts = District::query()->pluck('id', 'code')->all();
        }

        /** @var array<int, int> $states */
        $states = District::query()->pluck('state_id', 'id')->all();

        /** @var array<string, int> $subDistricts */
        $subDistricts = SubDistrict::query()->pluck('id', 'code')->all();

        $now = now();
        $chunk = [];
        $written = 0;

        foreach (GeographySeeder::read(database_path('data/kerala-schools.csv')) as $row) {
            $districtId = $districts[$row['district_code']] ?? null;

            if ($districtId === null) {
                continue;
            }

            $chunk[] = [
                'code' => $row['code'],
                'name_en' => $row['name'],
                // Sametham publishes school names in English only. Leaving this
                // null is honest; the search scope already covers both columns.
                'name_ml' => null,
                'sub_district_id' => $subDistricts[$row['sub_district_code']] ?? null,
                'district_id' => $districtId,
                'state_id' => $states[$districtId] ?? null,
                'place' => $row['place'] !== '' ? $row['place'] : null,
                'local_body_type' => $row['local_body_type'] !== '' ? $row['local_body_type'] : null,
                'assembly_constituency' => $row['assembly_constituency'] !== '' ? $row['assembly_constituency'] : null,
                'parliament_constituency' => $row['parliament_constituency'] !== '' ? $row['parliament_constituency'] : null,
                'category' => $row['category'] !== '' ? $row['category'] : null,
                'management' => $row['management'] !== '' ? $row['management'] : null,
                'class_from' => $row['class_from'] !== '' ? (int) $row['class_from'] : null,
                'class_to' => $row['class_to'] !== '' ? (int) $row['class_to'] : null,
                'phone' => $row['phone'] !== '' ? $row['phone'] : null,
                'latitude' => $row['latitude'] !== '' ? $row['latitude'] : null,
                'longitude' => $row['longitude'] !== '' ? $row['longitude'] : null,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];

            if (count($chunk) === self::CHUNK) {
                $written += $this->write($chunk);
                $chunk = [];
            }
        }

        if ($chunk !== []) {
            $written += $this->write($chunk);
        }

        $this->command->info("Seeded {$written} schools.");
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     */
    private function write(array $rows): int
    {
        School::query()->upsert($rows, ['code'], [
            'name_en', 'sub_district_id', 'district_id', 'state_id',
            'place', 'local_body_type', 'assembly_constituency', 'parliament_constituency',
            'category', 'management', 'class_from', 'class_to', 'phone',
            'latitude', 'longitude', 'is_active',
        ]);

        return count($rows);
    }
}
