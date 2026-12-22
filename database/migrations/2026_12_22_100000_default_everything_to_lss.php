<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Everything is LSS, for now - the first step of docs/exam-tracks-plan.md.
 *
 *  - subjects, topics, levels, banners and daily quizzes get an exam category,
 *    which they will need once each category is its own world;
 *  - every existing student, question, group, subject, topic, level, banner,
 *    daily quiz, answer and daily stat is put on LSS;
 *  - every class is ticked against LSS, so `ExamCategory::forGrade()` - which
 *    picks the lowest `order` - answers LSS for any class and a new student
 *    lands there too. This is the same change an admin could make on the exam
 *    category screen; untick the classes again to undo it;
 *  - LSS becomes the database default of every exam_category_id column, so a
 *    row created without one is LSS rather than nothing.
 *
 * Leaderboard rows for any other category are derived data and are removed; run
 * `quiz:rebuild-leaderboards` for each period afterwards so the LSS boards take
 * in the students who moved.
 *
 * On a fresh database (no LSS row yet) only the columns are added.
 */
return new class extends Migration
{
    /** Tables that gain an exam category here. */
    private const NEW_COLUMNS = ['subjects', 'topics', 'levels', 'banners', 'daily_quizzes'];

    /** Tables whose existing exam category is replaced by LSS. */
    private const RETAG = [
        'students', 'questions', 'question_groups', 'ai_generation_batches',
        'question_responses', 'daily_student_stats',
        ...self::NEW_COLUMNS,
    ];

    /** Columns that default to LSS from now on. */
    private const DEFAULTED = ['students', 'questions', 'question_groups', ...self::NEW_COLUMNS];

    public function up(): void
    {
        foreach (self::NEW_COLUMNS as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->foreignId('exam_category_id')->nullable()->constrained()->nullOnDelete();
            });
        }

        $lss = DB::table('exam_categories')->where('code', 'LSS')->value('id');

        if ($lss === null) {
            return;
        }

        $lss = (int) $lss;

        foreach (self::RETAG as $table) {
            DB::table($table)->update(['exam_category_id' => $lss]);
        }

        // Boards for other categories are rebuilt from the re-tagged answers.
        DB::table('leaderboard_entries')->whereNotIn('exam_category_id', [0, $lss])->delete();

        DB::table('exam_category_grade')->insertOrIgnore(
            DB::table('grades')->pluck('id')
                ->map(fn ($gradeId) => ['exam_category_id' => $lss, 'grade_id' => $gradeId])
                ->all(),
        );

        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (self::DEFAULTED as $table) {
                DB::statement("ALTER TABLE `{$table}` ALTER COLUMN `exam_category_id` SET DEFAULT {$lss}");
            }
        }
    }

    /**
     * Drops the new columns and the defaults. The re-tagging is not undone - the
     * categories things had before are not recorded anywhere.
     */
    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            foreach (['students', 'questions', 'question_groups'] as $table) {
                DB::statement("ALTER TABLE `{$table}` ALTER COLUMN `exam_category_id` DROP DEFAULT");
            }
        }

        foreach (self::NEW_COLUMNS as $table) {
            Schema::table($table, function (Blueprint $t): void {
                $t->dropConstrainedForeignId('exam_category_id');
            });
        }
    }
};
