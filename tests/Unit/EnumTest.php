<?php

declare(strict_types=1);

use App\Enums\ContentStatus;
use App\Enums\Difficulty;
use App\Enums\QuestionType;

it('orders difficulty easy to hard', function () {
    expect(Difficulty::Easy->level())->toBeLessThan(Difficulty::Medium->level());
    expect(Difficulty::Medium->level())->toBeLessThan(Difficulty::Hard->level());

    expect(Difficulty::ascending())->toBe([Difficulty::Easy, Difficulty::Medium, Difficulty::Hard]);
});

it('walks the difficulty ladder in both directions', function () {
    expect(Difficulty::Easy->next())->toBe(Difficulty::Medium);
    expect(Difficulty::Hard->next())->toBeNull();
    expect(Difficulty::Medium->previous())->toBe(Difficulty::Easy);
    expect(Difficulty::Easy->previous())->toBeNull();
});

it('reads points from config so nothing is hard-coded', function () {
    config()->set('quiz.scoring.points', ['easy' => 1, 'medium' => 2, 'hard' => 3]);

    expect(Difficulty::Hard->points())->toBe(3);
});

it('knows which question types keep answers in options vs payload', function () {
    expect(QuestionType::Mcq->usesOptions())->toBeTrue();
    expect(QuestionType::TrueFalse->usesOptions())->toBeTrue();
    expect(QuestionType::ImageIdentify->usesOptions())->toBeTrue();

    expect(QuestionType::Match->usesPayload())->toBeTrue();
    expect(QuestionType::FillBlank->usesPayload())->toBeTrue();
});

it('only ever treats active content as servable', function () {
    expect(ContentStatus::Active->isServable())->toBeTrue();

    foreach ([ContentStatus::Draft, ContentStatus::Inactive, ContentStatus::Archived] as $status) {
        expect($status->isServable())->toBeFalse();
    }
});

it('exposes labelled options for admin dropdowns', function () {
    expect(QuestionType::options())->toBe([
        'mcq' => 'Multiple Choice',
        'true_false' => 'True / False',
        'image_identify' => 'Image Identification',
        'match' => 'Match the Following',
        'fill_blank' => 'Fill in the Blanks',
    ]);
});
