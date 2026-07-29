<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\District;
use App\Models\State;
use App\Models\SubDistrict;
use Illuminate\Database\Seeder;

/**
 * Kerala and its 14 revenue districts. Sub-districts and the school master list
 * arrive as a spreadsheet via `php artisan schools:import`; a couple of
 * sub-districts are seeded here so the cascading dropdowns are usable immediately.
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

        foreach (self::DISTRICTS as $code => [$nameEn, $nameMl]) {
            District::query()->updateOrCreate(
                ['state_id' => $kerala->id, 'code' => $code],
                ['name_en' => $nameEn, 'name_ml' => $nameMl, 'is_active' => true],
            );
        }

        // A placeholder sub-district per district keeps registration working before
        // the real master list is imported.
        District::query()->each(function (District $district): void {
            SubDistrict::query()->updateOrCreate(
                ['district_id' => $district->id, 'code' => $district->code.'-01'],
                [
                    'name_en' => $district->name_en,
                    'name_ml' => $district->name_ml,
                    'is_active' => true,
                ],
            );
        });
    }
}
