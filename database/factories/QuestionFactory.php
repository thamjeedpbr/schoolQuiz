<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\Medium;
use App\Enums\QuestionType;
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

    public function draft(): static
    {
        return $this->state(fn (): array => ['status' => ContentStatus::Draft]);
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
