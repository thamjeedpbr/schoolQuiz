<?php

declare(strict_types=1);

it('explains every feature in both languages, without signing in', function () {
    $response = $this->getJson('/api/v1/tutorial')->assertOk();

    expect($response)->toBeSuccessEnvelope()
        ->and($response->json('data'))->not->toBeEmpty();

    foreach ($response->json('data') as $topic) {
        expect($topic)->toHaveKeys(['key', 'emoji', 'title.ml', 'title.en', 'steps.ml', 'steps.en'])
            ->and(count($topic['steps']['ml']))->toBe(count($topic['steps']['en']), $topic['key']);
    }
});
