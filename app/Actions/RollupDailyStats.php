<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\DailyUserStat;
use App\Models\QuestionResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Folds one answer into the daily rollup that every leaderboard is built from.
 *
 * Two rows are touched per answer: the per-subject row and the subject_id = 0 row
 * holding that day's combined total. Both are upserts, so the daily board is always
 * live rather than waiting for a nightly pass; RepairDailyStats only reconciles.
 *
 * The student's grouping is copied from the response rather than read from the
 * user, so a rollup written in March keeps March's school even if they move in May.
 *
 * A row is per exam category as well as per day and subject: points stay in the
 * category they were earned in, so a child who switches category mid-day starts
 * a second row rather than carrying the morning's points across.
 */
final class RollupDailyStats
{
    public function __invoke(QuestionResponse $response): void
    {
        $date = $response->answered_at->toDateString();

        foreach ([(int) $response->subject_id, 0] as $subjectId) {
            $this->upsert($response, $date, $subjectId);
        }
    }

    private function upsert(QuestionResponse $response, string $date, int $subjectId): void
    {
        $stat = DailyUserStat::query()->firstOrNew([
            'student_id' => $response->student_id,
            'stat_date' => $date,
            'exam_category_id' => (int) $response->exam_category_id,
            'subject_id' => $subjectId,
        ]);

        // Set on every write, not only on create: a student who changes school
        // mid-day should have the rest of that day counted where they are now.
        $stat->fill([
            'student_grade_id' => (int) $response->student_grade_id,
            'school_id' => (int) $response->school_id,
            'sub_district_id' => (int) $response->sub_district_id,
            'district_id' => (int) $response->district_id,
            'state_id' => (int) $response->state_id,
        ]);

        $stat->points += $response->points_awarded;
        $stat->answered++;
        $response->is_correct ? $stat->correct++ : $stat->wrong++;
        $stat->time_spent_ms += $response->time_taken_ms;

        $stat->save();
    }

    /**
     * Rebuilds the rollup for a date range straight from question_responses.
     *
     * This is the reconciliation path: if the incremental upserts and a full
     * recomputation ever disagree, the responses are the truth.
     */
    public function rebuild(string $from, string $to): int
    {
        DailyUserStat::query()->whereBetween('stat_date', [$from, $to])->delete();

        $rows = DB::table('question_responses')
            ->selectRaw('student_id, DATE(answered_at) AS stat_date, subject_id')
            ->selectRaw('COALESCE(exam_category_id, 0) AS exam_category_id')
            ->selectRaw('SUM(points_awarded) AS points, COUNT(*) AS answered')
            ->selectRaw('SUM(is_correct) AS correct, SUM(1 - is_correct) AS wrong')
            ->selectRaw('SUM(time_taken_ms) AS time_spent_ms')
            ->selectRaw('MAX(id) AS last_id')
            ->whereBetween(DB::raw('DATE(answered_at)'), [$from, $to])
            ->groupBy('student_id', DB::raw('DATE(answered_at)'), DB::raw('COALESCE(exam_category_id, 0)'), 'subject_id')
            ->get();

        // The grouping as at the LAST answer, which is what the incremental path
        // leaves behind: the last in the subject for its row, and the last of the
        // day for the combined one. Never MAX(school_id) - that is whichever
        // school has the higher id, not the one the student moved to.
        $places = $this->placesAt($rows->pluck('last_id')->all());
        $lastOfDay = $rows->groupBy(fn (object $r): string => "{$r->student_id}|{$r->stat_date}|{$r->exam_category_id}")
            ->map(fn (Collection $day): int => (int) $day->max('last_id'));

        $written = 0;

        foreach ($rows as $row) {
            $this->insertRow([...(array) $row, ...$places[(int) $row->last_id]], (int) $row->subject_id);
            $written++;
        }

        // The combined rows are summed back out of the per-subject rows just
        // written, so the two can never disagree with each other.
        $combined = DB::table('daily_student_stats')
            ->selectRaw('student_id, stat_date, exam_category_id')
            ->selectRaw('SUM(points) AS points, SUM(answered) AS answered')
            ->selectRaw('SUM(correct) AS correct, SUM(wrong) AS wrong, SUM(time_spent_ms) AS time_spent_ms')
            ->whereBetween('stat_date', [$from, $to])
            ->where('subject_id', '!=', 0)
            ->groupBy('student_id', 'stat_date', 'exam_category_id')
            ->get();

        foreach ($combined as $row) {
            $last = $lastOfDay["{$row->student_id}|{$row->stat_date}|{$row->exam_category_id}"];
            $this->insertRow([...(array) $row, ...$places[$last]], 0);
            $written++;
        }

        return $written;
    }

    /**
     * The class, school and area each of these answers was given in.
     *
     * @param  array<int, int|string>  $responseIds
     * @return array<int, array<string, int>>
     */
    private function placesAt(array $responseIds): array
    {
        $places = [];

        foreach (array_chunk($responseIds, 1000) as $ids) {
            $answers = DB::table('question_responses')->whereIn('id', $ids)
                ->get(['id', 'student_grade_id', 'school_id', 'sub_district_id', 'district_id', 'state_id']);

            foreach ($answers as $answer) {
                $places[(int) $answer->id] = [
                    'student_grade_id' => (int) $answer->student_grade_id,
                    'school_id' => (int) $answer->school_id,
                    'sub_district_id' => (int) $answer->sub_district_id,
                    'district_id' => (int) $answer->district_id,
                    'state_id' => (int) $answer->state_id,
                ];
            }
        }

        return $places;
    }

    /** @param array<string, mixed> $row */
    private function insertRow(array $row, int $subjectId): void
    {
        DailyUserStat::query()->updateOrCreate(
            [
                'student_id' => $row['student_id'],
                'stat_date' => $row['stat_date'],
                'exam_category_id' => (int) $row['exam_category_id'],
                'subject_id' => $subjectId,
            ],
            [
                'points' => (int) $row['points'],
                'answered' => (int) $row['answered'],
                'correct' => (int) $row['correct'],
                'wrong' => (int) $row['wrong'],
                'time_spent_ms' => (int) $row['time_spent_ms'],
                'student_grade_id' => (int) $row['student_grade_id'],
                'school_id' => (int) $row['school_id'],
                'sub_district_id' => (int) $row['sub_district_id'],
                'district_id' => (int) $row['district_id'],
                'state_id' => (int) $row['state_id'],
            ],
        );
    }
}
