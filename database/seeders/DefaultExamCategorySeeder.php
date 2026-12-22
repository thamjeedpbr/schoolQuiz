<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Does for a freshly seeded database what migration
 * 2026_12_22_100000_default_everything_to_lss does for an existing one: anything
 * seeded without an exam category goes on LSS, every class is ticked against
 * LSS (lowest `order`, so `ExamCategory::forGrade()` answers LSS for any class
 * and new students land there), and LSS becomes the database default of every
 * exam_category_id column.
 *
 * ExamCategorySeeder keeps the real exam map (USS = classes 5-7, NMMS = 8-10);
 * this is the "everything is LSS for now" step on top of it, kept apart so the
 * feature suite - which seeds ExamCategorySeeder alone - still tests the map.
 *
 * The migration cannot do this on `migrate:fresh --seed` - it runs before the
 * LSS row exists - so this runs last in DatabaseSeeder instead. Safe to re-run.
 */
final class DefaultExamCategorySeeder extends Seeder
{
    /** Rows that belong to a category. */
    private const TAGGED = [
        'students', 'questions', 'question_groups', 'ai_generation_batches',
        'question_responses', 'daily_student_stats',
        'subjects', 'topics', 'levels', 'banners', 'daily_quizzes',
    ];

    /** Columns whose database default is LSS. */
    private const DEFAULTED = [
        'students', 'questions', 'question_groups',
        'subjects', 'topics', 'levels', 'banners', 'daily_quizzes',
    ];

    public function run(): void
    {
        $lss = DB::table('exam_categories')->where('code', 'LSS')->value('id');

        if ($lss === null) {
            return;
        }

        $lss = (int) $lss;

        DB::table('exam_category_grade')->insertOrIgnore(
            DB::table('grades')->pluck('id')
                ->map(fn ($gradeId) => ['exam_category_id' => $lss, 'grade_id' => $gradeId])
                ->all(),
        );

        foreach (self::TAGGED as $table) {
            DB::table($table)->whereNull('exam_category_id')->update(['exam_category_id' => $lss]);
        }

        // daily_student_stats uses 0, not NULL, for "no category".
        DB::table('daily_student_stats')->where('exam_category_id', 0)->update(['exam_category_id' => $lss]);

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::DEFAULTED as $table) {
                DB::statement("ALTER TABLE `{$table}` ALTER COLUMN `exam_category_id` SET DEFAULT {$lss}");
            }
        }
    }
}
