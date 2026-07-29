<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

pest()->extend(TestCase::class)->in('Unit');

/*
|--------------------------------------------------------------------------
| Helpers
|--------------------------------------------------------------------------
*/

/**
 * Pull from the feed until the given question is the one handed out.
 *
 * The feed serves one question at a time in a randomised order, so a test that
 * wants to answer a particular question has to ask for it. Returns false if the
 * question never comes up, which usually means it is not eligible.
 */
function serveUntil(App\Models\User $user, App\Models\Question $question, int $tries = 25): bool
{
    for ($i = 0; $i < $tries; $i++) {
        $response = test()->actingAs($user)->getJson('/api/v1/feed/next');

        if ($response->status() !== 200) {
            return false;
        }

        if (collect($response->json('data'))->contains('id', $question->id)) {
            return true;
        }
    }

    return false;
}

/*
|--------------------------------------------------------------------------
| Shared expectations
|--------------------------------------------------------------------------
| The response envelope is a contract with the Flutter and Vue clients, so it
| gets first-class expectations rather than ad-hoc assertions per test.
*/

expect()->extend('toBeSuccessEnvelope', function () {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'message', 'data', 'meta'])
        ->and($json['success'])->toBeTrue();

    return $this;
});

expect()->extend('toBePaginatedEnvelope', function () {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'data', 'meta'])
        ->and($json['success'])->toBeTrue()
        ->and($json['data'])->toBeArray()
        ->and($json['meta'])->toHaveKeys(['current_page', 'per_page', 'total', 'last_page']);

    return $this;
});

expect()->extend('toBeErrorEnvelope', function (?string $errorCode = null) {
    $json = $this->value->json();

    expect($json)->toHaveKeys(['success', 'message', 'error_code'])
        ->and($json['success'])->toBeFalse();

    if ($errorCode !== null) {
        expect($json['error_code'])->toBe($errorCode);
    }

    return $this;
});
