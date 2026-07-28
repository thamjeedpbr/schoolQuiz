<?php

declare(strict_types=1);

namespace App\Exceptions;

/**
 * The student has exhausted every servable question for this subject - everything
 * is either retired or not yet due for review. The app shows a "you've finished
 * everything here" state rather than an empty list.
 */
final class NoQuestionsAvailableException extends DomainException
{
    public function __construct(
        private readonly ?string $nextReviewAt = null,
        string $message = 'No questions are available right now.',
    ) {
        parent::__construct($message);
    }

    public function errorCode(): string
    {
        return 'NO_QUESTIONS_AVAILABLE';
    }

    public function status(): int
    {
        return 404;
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return ['next_review_at' => $this->nextReviewAt];
    }
}
