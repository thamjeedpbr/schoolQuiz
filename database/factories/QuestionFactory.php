<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
use App\Models\ExamCategory;
use App\Models\Grade;
use App\Models\Question;
use App\Models\Subject;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Question>
 */
final class QuestionFactory extends Factory
{
    protected $model = Question::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'medium' => Medium::Malayalam,
            'translation_group_id' => null,
            'grade_id' => Grade::query()->inRandomOrder()->value('id'),
            'subject_id' => Subject::query()->inRandomOrder()->value('id'),
            'topic_id' => null,
            'exam_category_id' => null,
            'type' => QuestionType::Mcq,
            'difficulty' => Difficulty::Easy,
            'body' => fake()->sentence().'?',
            'payload' => null,
            'explanation' => fake()->sentence(),
            'points' => null,
            'status' => ContentStatus::Active,
            'is_premium' => false,
            'year' => null,
            'source' => null,
            'tags' => null,
            'created_by' => null,
            'approved_by' => null,
            'approved_at' => null,
            // Verified by default, so a factory question is servable like the
            // tests expect. `unverified()` for the ones that must not be.
            'verified_at' => now(),
        ];
    }

    public function medium(Medium $medium): static
    {
        return $this->state(fn (): array => ['medium' => $medium]);
    }

    public function inGrade(int $number): static
    {
        return $this->state(fn (): array => [
            'grade_id' => Grade::query()->where('number', $number)->value('id'),
        ]);
    }

    public function inExamCategory(string $code): static
    {
        return $this->state(fn (): array => [
            'exam_category_id' => ExamCategory::query()->where('code', $code)->value('id'),
        ]);
    }

    public function subject(string $code): static
    {
        return $this->state(fn (): array => [
            'subject_id' => Subject::query()->where('code', $code)->value('id'),
        ]);
    }

    public function difficulty(Difficulty $difficulty): static
    {
        return $this->state(fn (): array => ['difficulty' => $difficulty]);
    }

    /** Published or not, but nobody has checked it - never served. */
    public function unverified(): static
    {
        return $this->state(fn (): array => ['verified_at' => null, 'verified_by' => null]);
    }

    public function draft(): static
    {
        return $this->state(fn (): array => ['status' => ContentStatus::Draft]);
    }

    public function type(QuestionType $type): static
    {
        return $this->state(fn (): array => ['type' => $type]);
    }

    /**
     * True/false, with the two options the grader expects.
     *
     * The body is left as the factory's sentence; a generated statement cannot be
     * meaningfully true or false, and the demo only needs the *shape* to be right
     * so the play screen and the graders have something of every type to chew on.
     */
    public function trueFalse(): static
    {
        return $this->state(fn (): array => ['type' => QuestionType::TrueFalse])
            ->afterCreating(function (Question $question): void {
                $labels = $question->medium === Medium::Malayalam ? ['ശരി', 'തെറ്റ്'] : ['True', 'False'];

                foreach ($labels as $i => $label) {
                    $question->options()->create([
                        'body' => $label,
                        'is_correct' => $i === 0,
                        'order' => $i,
                    ]);
                }
            });
    }

    /**
     * Match the following. The pairs are stored in order, and `MatchGrader` reads
     * "left i goes with right i" - so the payload IS the answer key.
     */
    public function matchPairs(int $count = 3): static
    {
        return $this->state(fn (): array => [
            'type' => QuestionType::Match,
            // Suffixed rather than fake()->unique(): the word list is small and
            // unique() is global to the run, so it runs dry a few hundred
            // questions in and takes the whole seed down with it.
            'payload' => ['pairs' => array_map(
                static fn (int $i): array => [
                    'left' => fake()->word()." {$i}",
                    'right' => fake()->word()." {$i}",
                ],
                range(1, $count),
            )],
        ]);
    }

    /** Fill in the blank, with one accepted answer per blank. */
    public function fillBlank(int $blanks = 1): static
    {
        return $this->state(function () use ($blanks): array {
            $payload = [];

            for ($position = 1; $position <= $blanks; $position++) {
                $payload[] = [
                    'position' => $position,
                    'accepted' => [fake()->word()."{$position}"],
                    'case_sensitive' => false,
                ];
            }

            return [
                'type' => QuestionType::FillBlank,
                'body' => fake()->sentence().' ______.',
                'payload' => ['blanks' => $payload],
            ];
        });
    }

    /** Four options with exactly one correct - the normal MCQ shape. */
    public function withOptions(int $count = 4, int $correctIndex = 0): static
    {
        return $this->afterCreating(function (Question $question) use ($count, $correctIndex): void {
            for ($i = 0; $i < $count; $i++) {
                $question->options()->create([
                    'body' => fake()->word(),
                    'is_correct' => $i === $correctIndex,
                    'order' => $i,
                ]);
            }
        });
    }
}
