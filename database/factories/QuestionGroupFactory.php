<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\Medium;
use App\Enums\QuestionGroupType;
use App\Models\Grade;
use App\Models\QuestionGroup;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<QuestionGroup>
 */
final class QuestionGroupFactory extends Factory
{
    protected $model = QuestionGroup::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'type' => QuestionGroupType::Quiz,
            'medium' => Medium::Malayalam,
            'name' => fake()->sentence(3),
            'description' => fake()->sentence(),
            'reference_text' => null,
            'video_url' => null,
            // Null by default: "any class" is the least surprising group in a
            // test, exactly as it is the least surprising question.
            'grade_id' => null,
            'subject_id' => null,
            'exam_category_id' => null,
            'order' => 0,
            'is_active' => true,
            'starts_at' => null,
            'ends_at' => null,
            'created_by' => null,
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

    public function readAndAnswer(): static
    {
        return $this->state(fn (): array => [
            'type' => QuestionGroupType::ReadAndAnswer,
            'reference_text' => fake()->paragraphs(3, true),
        ]);
    }

    public function watchAndAnswer(): static
    {
        return $this->state(fn (): array => [
            'type' => QuestionGroupType::WatchAndAnswer,
            'video_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        ]);
    }
}
