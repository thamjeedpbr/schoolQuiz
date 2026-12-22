<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Grade;
use App\Models\Subject;
use Illuminate\Database\Seeder;

/**
 * Classes 1-10 and the Kerala state-syllabus subjects, mapped to the classes that
 * actually offer them.
 */
final class TaxonomySeeder extends Seeder
{
    /** class number => Malayalam / English name */
    private const GRADES = [
        1 => ['ml' => 'ഒന്നാം ക്ലാസ്', 'en' => 'Class 1'],
        2 => ['ml' => 'രണ്ടാം ക്ലാസ്', 'en' => 'Class 2'],
        3 => ['ml' => 'മൂന്നാം ക്ലാസ്', 'en' => 'Class 3'],
        4 => ['ml' => 'നാലാം ക്ലാസ്', 'en' => 'Class 4'],
        5 => ['ml' => 'അഞ്ചാം ക്ലാസ്', 'en' => 'Class 5'],
        6 => ['ml' => 'ആറാം ക്ലാസ്', 'en' => 'Class 6'],
        7 => ['ml' => 'ഏഴാം ക്ലാസ്', 'en' => 'Class 7'],
        8 => ['ml' => 'എട്ടാം ക്ലാസ്', 'en' => 'Class 8'],
        9 => ['ml' => 'ഒൻപതാം ക്ലാസ്', 'en' => 'Class 9'],
        10 => ['ml' => 'പത്താം ക്ലാസ്', 'en' => 'Class 10'],
    ];

    /** code => [name, order, classes that offer it] */
    private const SUBJECTS = [
        'MALAYALAM' => [['ml' => 'മലയാളം', 'en' => 'Malayalam'], 1, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]],
        'ENGLISH' => [['ml' => 'ഇംഗ്ലീഷ്', 'en' => 'English'], 2, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]],
        'MATHS' => [['ml' => 'ഗണിതം', 'en' => 'Mathematics'], 3, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]],
        'EVS' => [['ml' => 'പരിസരപഠനം', 'en' => 'Environmental Science'], 4, [1, 2, 3, 4]],
        'BASIC_SCIENCE' => [['ml' => 'അടിസ്ഥാന ശാസ്ത്രം', 'en' => 'Basic Science'], 5, [5, 6, 7, 8, 9, 10]],
        'SOCIAL_SCIENCE' => [['ml' => 'സാമൂഹ്യശാസ്ത്രം', 'en' => 'Social Science'], 6, [5, 6, 7, 8, 9, 10]],
        'HINDI' => [['ml' => 'ഹിന്ദി', 'en' => 'Hindi'], 7, [5, 6, 7, 8, 9, 10]],
        'GK' => [['ml' => 'പൊതുവിജ്ഞാനം', 'en' => 'General Knowledge'], 8, [1, 2, 3, 4, 5, 6, 7, 8, 9, 10]],
    ];

    public function run(): void
    {
        foreach (self::GRADES as $number => $name) {
            Grade::query()->updateOrCreate(
                ['number' => $number],
                ['name' => $name, 'is_active' => true],
            );
        }

        $gradeIds = Grade::query()->pluck('id', 'number');

        foreach (self::SUBJECTS as $code => [$name, $order, $gradeNumbers]) {
            // The default category's subjects: a code is unique only within a
            // category, and a re-run must not rewrite another category's.
            $subject = Subject::query()->inExamCategory(null)->updateOrCreate(
                ['code' => $code],
                ['name' => $name, 'order' => $order, 'is_active' => true],
            );

            $subject->grades()->sync(
                collect($gradeNumbers)
                    ->mapWithKeys(fn (int $n): array => [$gradeIds[$n] => ['order' => $order]])
                    ->all(),
            );
        }
    }
}
