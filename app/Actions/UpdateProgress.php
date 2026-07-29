<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\Difficulty;
use App\Models\Question;
use App\Models\Student;
use App\Models\UserSubjectProgress;
use App\Models\UserTopicProgress;

/**
 * Updates per-subject and per-topic mastery after an answer, and moves the student
 * between difficulty bands.
 *
 * Promotion uses a rolling window rather than lifetime accuracy: a student who
 * struggled early should still be able to climb, and one who has started slipping
 * should drop back before they get stuck on hard questions.
 */
final class UpdateProgress
{
    public function __invoke(Student $student, Question $question, bool $isCorrect): void
    {
        $this->updateSubject($student, $question, $isCorrect);
        $this->updateTopic($student, $question, $isCorrect);
    }

    private function updateSubject(Student $student, Question $question, bool $isCorrect): void
    {
        $progress = UserSubjectProgress::query()->firstOrCreate([
            'student_id' => $student->id,
            'subject_id' => $question->subject_id,
        ]);

        $progress->answered++;
        $progress->band_answered++;

        if ($isCorrect) {
            $progress->correct++;
            $progress->band_correct++;
            $progress->streak_correct++;
        } else {
            $progress->wrong++;
            $progress->streak_correct = 0;
        }

        $progress->accuracy = $this->percentage($progress->correct, $progress->answered);
        $progress->mastery = $progress->accuracy;
        $progress->last_activity_at = now();

        $this->adjustBand($progress);

        $progress->save();
    }

    private function updateTopic(Student $student, Question $question, bool $isCorrect): void
    {
        if ($question->topic_id === null) {
            return;
        }

        $progress = UserTopicProgress::query()->firstOrCreate([
            'student_id' => $student->id,
            'topic_id' => $question->topic_id,
        ]);

        $progress->answered++;
        $isCorrect ? $progress->correct++ : $progress->wrong++;
        $progress->accuracy = $this->percentage($progress->correct, $progress->answered);
        $progress->last_activity_at = now();

        $progress->save();
    }

    /**
     * Promote once the window is both long enough and accurate enough; demote when
     * it is clearly too hard. Either way the window resets, so the next decision is
     * made on fresh evidence.
     */
    private function adjustBand(UserSubjectProgress $progress): void
    {
        $window = (int) config('quiz.difficulty.promote_window');

        if ($progress->band_answered < $window) {
            return;
        }

        $accuracy = $this->percentage($progress->band_correct, $progress->band_answered);

        $next = match (true) {
            $accuracy >= (float) config('quiz.difficulty.promote_accuracy')
                => $progress->current_difficulty->next(),
            $accuracy < (float) config('quiz.difficulty.demote_accuracy')
                => $progress->current_difficulty->previous(),
            default => null,
        };

        if ($next instanceof Difficulty) {
            $progress->current_difficulty = $next;
        }

        // Reset regardless: a window that produced no change has still been spent.
        $progress->band_answered = 0;
        $progress->band_correct = 0;
    }

    private function percentage(int $part, int $total): float
    {
        return $total > 0 ? round($part / $total * 100, 2) : 0.0;
    }
}
