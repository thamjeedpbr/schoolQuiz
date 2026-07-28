<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Languages
    |--------------------------------------------------------------------------
    | Translatable content is stored as {"ml": "...", "en": "..."} JSON. Adding a
    | language here is all that is needed - no migration.
    */

    'locales' => ['ml', 'en'],
    'fallback_locale' => 'ml',

    /*
    |--------------------------------------------------------------------------
    | Feed
    |--------------------------------------------------------------------------
    | How many questions are served at a time, how many of those slots may go to
    | due review questions, and how long a served-but-unanswered question is
    | reserved before it returns to the pool.
    */

    'feed' => [
        'default_limit' => 3,
        'max_limit' => 3,
        'review_ratio' => 0.34,
        'serve_grace_minutes' => 30,
    ],

    /*
    |--------------------------------------------------------------------------
    | Difficulty progression
    |--------------------------------------------------------------------------
    | Per student, per subject. Promote easy -> medium -> hard once the rolling
    | window is accurate enough; demote so a struggling student is not stranded.
    */

    'difficulty' => [
        'promote_window' => 10,
        'promote_accuracy' => 75,
        'demote_accuracy' => 40,
    ],

    /*
    |--------------------------------------------------------------------------
    | Review ladder
    |--------------------------------------------------------------------------
    | A wrong answer comes back after ladder[wrong_attempts]; the final interval
    | repeats. Answering correctly retires the question permanently.
    */

    'review' => [
        'ladder' => ['1 hour', '6 hours', '1 day', '3 days', '7 days'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Scoring
    |--------------------------------------------------------------------------
    | Points are the ranking currency. Only a question's FIRST attempt scores -
    | without that, deliberately answering wrong then right would farm the
    | leaderboards, since wrong questions are re-served by design.
    */

    'scoring' => [
        'points' => ['easy' => 5, 'medium' => 10, 'hard' => 15],
        'wrong_points' => 0,
        'first_attempt_only' => true,
        'daily_cap' => 300,
        'speed_bonus' => [
            'enabled' => true,
            'within_ms' => 8000,
            'bonus' => 2,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | XP
    |--------------------------------------------------------------------------
    | XP is the progression currency (levels), separate from ranking points.
    */

    'xp' => [
        'correct' => 10,
        'wrong' => 2,
        'daily_reward' => 50,
    ],

    /*
    |--------------------------------------------------------------------------
    | Ranking
    |--------------------------------------------------------------------------
    */

    'ranking' => [
        'page_size' => 50,
        'topper_count' => 10,
    ],

];
