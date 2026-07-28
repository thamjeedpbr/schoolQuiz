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
