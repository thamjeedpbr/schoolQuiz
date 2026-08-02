<?php

declare(strict_types=1);

use App\Enums\QuestionType;
use App\Models\Question;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\QuestionSeeder;
use Database\Seeders\TaxonomySeeder;

/**
 * The seeded bank must be answerable.
 *
 * A question whose type does not match its stored answer data is not a cosmetic
 * problem - the grader reads one or the other, so the question is either
 * ungradeable or auto-wrong. These held once and then quietly stopped: the
 * image_identify pair shipped for months asking "which bird is in the picture?"
 * with no picture attached.
 */
beforeEach(function () {
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(QuestionSeeder::class);
});

it('seeds every question type', function (): void {
    $seeded = Question::query()->pluck('type')->unique()->map(fn (QuestionType $t) => $t->value);

    expect($seeded->sort()->values()->all())
        ->toBe(collect(QuestionType::cases())->map(fn ($t) => $t->value)->sort()->values()->all());
});

it('gives every option-based question at least two options and a correct one', function (): void {
    $questions = Question::query()->with('options')->get()
        ->filter(fn (Question $q) => $q->type->usesOptions());

    expect($questions)->not->toBeEmpty();

    foreach ($questions as $question) {
        expect($question->options)->toHaveCount(
            $question->type === QuestionType::TrueFalse ? 2 : 4,
            "question {$question->id} ({$question->type->value})",
        );
        expect($question->options->where('is_correct', true))->not->toBeEmpty();
    }
});

it('gives every payload-based question its answer key and no options', function (): void {
    $questions = Question::query()->with('options')->get()
        ->filter(fn (Question $q) => $q->type->usesPayload());

    expect($questions)->not->toBeEmpty();

    foreach ($questions as $question) {
        $key = $question->type === QuestionType::Match ? 'pairs' : 'blanks';

        expect($question->payload[$key] ?? [])->not->toBeEmpty("question {$question->id} has no {$key}");
        expect($question->options)->toBeEmpty("question {$question->id} carries options it cannot use");
    }
});

/**
 * The one that was actually broken. An image-identification question with no
 * image asks a child about a picture that is not there.
 */
it('attaches a picture to every image-identification question', function (): void {
    $questions = Question::query()->where('type', QuestionType::ImageIdentify)->get();

    expect($questions)->not->toBeEmpty();

    foreach ($questions as $question) {
        expect($question->imageUrl())->not->toBeNull("question {$question->id} has no image");
    }
});

it('links each pair across the two mediums', function (): void {
    foreach (Question::query()->get() as $question) {
        expect($question->translation_group_id)->not->toBeNull();
        expect($question->translations()->count())->toBe(1, "question {$question->id} has no twin");
    }
});
