<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ExamCategory;
use App\Models\Grade;
use Illuminate\Database\Seeder;

/**
 * The starting exam categories. These are seed DATA, not rules baked into code -
 * an admin can add a fourth category, rename these, or move a class from one
 * category to another through the admin API without a deploy.
 *
 * `order` is the priority used when a class has been ticked against more than one
 * category: the lowest wins.
 */
final class ExamCategorySeeder extends Seeder
{
    /** code => [name, short, description, order, class numbers, published] */
    private const CATEGORIES = [
        'LSS' => [
            ['ml' => 'എൽ.എസ്.എസ്', 'en' => 'LSS'],
            'LSS',
            [
                'ml' => 'നാലാം ക്ലാസ് വരെയുള്ള വിദ്യാർത്ഥികൾക്കുള്ള സ്കോളർഷിപ്പ് പരീക്ഷ',
                'en' => 'Lower Primary Scholarship - for students up to Class 4',
            ],
            1,
            [1, 2, 3, 4],
            true,
        ],
        'USS' => [
            ['ml' => 'യു.എസ്.എസ്', 'en' => 'USS'],
            'USS',
            [
                'ml' => 'ഏഴാം ക്ലാസ് വരെയുള്ള വിദ്യാർത്ഥികൾക്കുള്ള സ്കോളർഷിപ്പ് പരീക്ഷ',
                'en' => 'Upper Primary Scholarship - for students in Classes 5 to 7',
            ],
            2,
            [5, 6, 7],
            false,
        ],
        'NMMS' => [
            ['ml' => 'എൻ.എം.എം.എസ്', 'en' => 'NMMS'],
            'NMMS',
            [
                'ml' => 'എട്ടാം ക്ലാസ് മുതലുള്ള വിദ്യാർത്ഥികൾക്കുള്ള സ്കോളർഷിപ്പ് പരീക്ഷ',
                'en' => 'National Means-cum-Merit Scholarship - for students in Classes 8 to 10',
            ],
            3,
            [8, 9, 10],
            false,
        ],
        // No classes: a PSC candidate is not in a school class. Switched off
        // until it has subjects, levels and questions of its own.
        'PSC' => [
            ['ml' => 'പി.എസ്.സി', 'en' => 'PSC'],
            'PSC',
            [
                'ml' => 'കേരള പബ്ലിക് സർവീസ് കമ്മീഷൻ പരീക്ഷകൾ',
                'en' => 'Kerala Public Service Commission exams',
            ],
            4,
            [],
            false,
        ],
    ];

    /** Categories with no classes, seeded switched off. */
    private const WITHOUT_CLASSES = ['PSC'];

    public function run(): void
    {
        $gradeIds = Grade::query()->pluck('id', 'number');

        foreach (self::CATEGORIES as $code => [$name, $short, $description, $order, $gradeNumbers, $published]) {
            $category = ExamCategory::query()->updateOrCreate(
                ['code' => $code],
                [
                    'name' => $name,
                    'short_name' => $short,
                    'description' => $description,
                    'order' => $order,
                    'is_active' => ! in_array($code, self::WITHOUT_CLASSES, true),
                    'is_published' => $published,
                    'uses_grades' => ! in_array($code, self::WITHOUT_CLASSES, true),
                ],
            );

            $category->grades()->sync(
                collect($gradeNumbers)->map(fn (int $n) => $gradeIds[$n])->all(),
            );
        }
    }
}
