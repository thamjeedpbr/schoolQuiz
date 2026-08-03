<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\District;
use App\Models\State;
use App\Models\SubDistrict;
use Illuminate\Database\Seeder;

/**
 * Kerala, its 14 revenue districts and the 248 units beneath them.
 *
 * A district is covered by its development blocks in the countryside and by its
 * municipalities and corporations in the towns - together they partition the
 * district exactly once, which is what a ranking scope needs. Sametham leaves the
 * block column empty for a school inside an urban body, and that is how the two
 * halves are told apart when `database/data/kerala-sub-districts.csv` is built.
 *
 * Kottayam the block and Kottayam the municipality are different places, so where
 * a name is used twice in one district the kind is appended to it.
 *
 * The names come from KITE's Sametham directory - see `database/data/README.md`.
 * The schools themselves are far too many to seed alongside them (every feature
 * test seeds this class), so they live in {@see SchoolSeeder}.
 *
 * Malayalam names exist only for the state and the districts; Sametham publishes
 * the rest in English, and an invented transliteration would be worse than none.
 */
final class GeographySeeder extends Seeder
{
    private const DISTRICTS = [
        'TVM' => ['Thiruvananthapuram', 'തിരുവനന്തപുരം'],
        'KLM' => ['Kollam', 'കൊല്ലം'],
        'PTA' => ['Pathanamthitta', 'പത്തനംതിട്ട'],
        'ALP' => ['Alappuzha', 'ആലപ്പുഴ'],
        'KTM' => ['Kottayam', 'കോട്ടയം'],
        'IDK' => ['Idukki', 'ഇടുക്കി'],
        'EKM' => ['Ernakulam', 'എറണാകുളം'],
        'TSR' => ['Thrissur', 'തൃശൂർ'],
        'PKD' => ['Palakkad', 'പാലക്കാട്'],
        'MLP' => ['Malappuram', 'മലപ്പുറം'],
        'KKD' => ['Kozhikode', 'കോഴിക്കോട്'],
        'WYD' => ['Wayanad', 'വയനാട്'],
        'KNR' => ['Kannur', 'കണ്ണൂർ'],
        'KSD' => ['Kasaragod', 'കാസർകോട്'],
    ];

    public function run(): void
    {
        $kerala = State::query()->updateOrCreate(
            ['code' => 'KL'],
            ['name_en' => 'Kerala', 'name_ml' => 'കേരളം', 'is_active' => true],
        );

        $now = now();

        // Bulk upsert rather than a row at a time: this seeder runs in the
        // beforeEach of most of the feature suite, so its query count is felt.
        District::query()->upsert(
            collect(self::DISTRICTS)
                ->map(fn (array $names, string $code): array => [
                    'state_id' => $kerala->id,
                    'code' => $code,
                    'name_en' => $names[0],
                    'name_ml' => $names[1],
                    'is_active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all(),
            ['state_id', 'code'],
            ['name_en', 'name_ml', 'is_active'],
        );

        /** @var array<string, int> $districtIds */
        $districtIds = District::query()
            ->where('state_id', $kerala->id)
            ->pluck('id', 'code')
            ->all();

        $rows = [];

        foreach (self::read(database_path('data/kerala-sub-districts.csv')) as $row) {
            $districtId = $districtIds[$row['district_code']] ?? null;

            if ($districtId === null) {
                continue;
            }

            $rows[] = [
                'district_id' => $districtId,
                'code' => $row['code'],
                'name_en' => $row['name'],
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            SubDistrict::query()->upsert($chunk, ['district_id', 'code'], ['name_en', 'is_active']);
        }
    }

    /**
     * @return \Generator<int, array<string, string>>
     */
    public static function read(string $path): \Generator
    {
        $handle = fopen($path, 'r');

        if ($handle === false) {
            throw new \RuntimeException("Cannot read {$path}.");
        }

        try {
            $header = fgetcsv($handle, escape: '');

            if (! is_array($header)) {
                return;
            }

            /** @var list<string> $header */
            while (($line = fgetcsv($handle, escape: '')) !== false) {
                // A blank line comes back as a single null cell, not an empty row.
                if ($line === [null]) {
                    continue;
                }

                /** @var array<string, string> $row */
                $row = array_combine($header, array_map(
                    fn (?string $value): string => trim((string) $value),
                    $line,
                ));

                yield $row;
            }
        } finally {
            fclose($handle);
        }
    }
}
