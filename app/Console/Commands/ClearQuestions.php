<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ExamCategory;
use App\Models\Question;
use App\Models\QuestionGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

/**
 * Empties the question bank, and everything that only exists because of it.
 *
 * For clearing demo content before the real papers go in. Accounts, students,
 * schools, the taxonomy, plans and subscriptions are never touched.
 *
 * An answer cannot outlive its question - `question_responses` cascades from
 * `questions` - so the answer history goes with the bank whether or not it is
 * asked for. What those answers EARNED is a separate decision: points, levels,
 * streaks, badges and the boards are caches and rollups of the answers, and
 * without `--scores` they are left standing with nothing behind them.
 */
final class ClearQuestions extends Command
{
    /**
     * Child tables first, so the deletes never lean on a cascade.
     *
     * @var list<string>
     */
    private const BANK = [
        'daily_quiz_answers',
        'daily_quiz_question',
        'daily_quizzes',
        'question_group_question',
        'question_groups',
        'student_question_states',
        'question_responses',
        'question_options',
        'questions',
    ];

    /**
     * Everything derived from the answers.
     *
     * @var list<string>
     */
    private const SCORES = [
        'leaderboard_entries',
        'topper_awards',
        'daily_student_stats',
        'student_subject_progress',
        'student_topic_progress',
        'badge_student',
    ];

    protected $signature = 'quiz:clear-questions
                            {--scores : also reset the points, XP, levels, streaks, badges and boards the answers earned}
                            {--dry-run : show what would be deleted and stop}
                            {--force : do not ask for confirmation}';

    protected $description = 'Delete every question, question group, daily quiz and answer record';

    public function handle(): int
    {
        $scores = (bool) $this->option('scores');
        $tables = [...self::BANK, ...($scores ? self::SCORES : [])];

        $this->table(['Table', 'Rows'], [
            ...array_map(fn (string $table): array => [$table, DB::table($table)->count()], $tables),
            ['media (question and group images)', $this->media()->count()],
        ]);

        if ($this->option('dry-run')) {
            $this->info('Dry run - nothing was deleted.');

            return self::SUCCESS;
        }

        $database = DB::connection()->getDatabaseName();

        if (! $this->option('force') && ! $this->confirm("Delete all of the above from [{$database}]? This cannot be undone.")) {
            $this->warn('Nothing was deleted.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($tables, $scores): void {
            foreach ($tables as $table) {
                DB::table($table)->delete();
            }

            if ($scores) {
                $this->resetStudents();
            }
        });

        // Last and outside the transaction: deleting a media row removes its
        // files, and a file cannot be rolled back.
        $this->media()->lazyById()->each(fn (Media $media) => $media->delete());

        $this->info($scores
            ? 'Question bank, answer history and scores cleared.'
            : 'Question bank and answer history cleared. Points, levels and the boards were kept - pass --scores to reset them too.');

        return self::SUCCESS;
    }

    /**
     * Put every student back to what they hold without any answers. Points and XP
     * come only from answers, so they go to zero, and the level with them. Coins
     * from daily rewards are not the bank's to take and are kept.
     */
    private function resetStudents(): void
    {
        DB::table('students')->update([
            'points_total' => 0,
            'xp_total' => 0,
            'total_answered' => 0,
            'total_correct' => 0,
            'total_wrong' => 0,
            'accuracy' => 0,
            'total_time_ms' => 0,
            'streak_current' => 0,
            'streak_best' => 0,
            'last_activity_date' => null,
        ]);

        // Points parked in other categories came from the same answers.
        DB::table('student_category_progress')->delete();

        $default = (int) ExamCategory::defaultId();

        // A second statement because MySQL would otherwise read xp_total
        // before the update above had written it. The level is derived: the
        // highest one whose xp_required has been reached, or 1 when none has.
        DB::table('students')->update([
            // On the student's own category's ladder; a null category on either
            // side is the default category.
            'level' => DB::raw('(select coalesce(max(level_number), 1) from levels where levels.xp_required <= students.xp_total'
                .' and coalesce(levels.exam_category_id, '.$default.') = coalesce(students.exam_category_id, '.$default.'))'),
        ]);
    }

    /** @return \Illuminate\Database\Eloquent\Builder<Media> */
    private function media()
    {
        return Media::query()->whereIn('model_type', [
            (new Question)->getMorphClass(),
            (new QuestionGroup)->getMorphClass(),
        ]);
    }
}
