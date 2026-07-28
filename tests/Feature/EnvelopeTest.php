<?php

declare(strict_types=1);

use App\Exceptions\NoQuestionsAvailableException;
use Illuminate\Support\Facades\Route;

it('returns the success envelope', function () {
    $response = $this->getJson('/api/v1/ping');

    $response->assertOk();

    expect($response)->toBeSuccessEnvelope();
    expect($response->json('message'))->toBe('pong');
    expect($response->json('data.version'))->toBe('v1');
});

it('returns the error envelope for an unknown route', function () {
    $response = $this->getJson('/api/v1/does-not-exist');

    $response->assertNotFound();

    expect($response)->toBeErrorEnvelope('NOT_FOUND');
});

it('returns the error envelope when unauthenticated', function () {
    Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_test/secret', fn () => 'nope');

    $response = $this->getJson('/api/v1/_test/secret');

    $response->assertUnauthorized();

    expect($response)->toBeErrorEnvelope('UNAUTHENTICATED');
});

it('returns the error envelope for validation failures', function () {
    Route::middleware('api')->post('/api/v1/_test/validate', function () {
        request()->validate(['email' => 'required|email']);
    });

    $response = $this->postJson('/api/v1/_test/validate', ['email' => 'not-an-email']);

    $response->assertStatus(422);

    expect($response)->toBeErrorEnvelope('VALIDATION_ERROR');
    expect($response->json('errors.email'))->toBeArray();
});

it('renders a domain exception with its own error code and status', function () {
    Route::middleware('api')->get('/api/v1/_test/domain', function () {
        throw new NoQuestionsAvailableException(nextReviewAt: '2026-07-29T10:00:00+00:00');
    });

    $response = $this->getJson('/api/v1/_test/domain');

    $response->assertStatus(404);

    expect($response)->toBeErrorEnvelope('NO_QUESTIONS_AVAILABLE');
    expect($response->json('next_review_at'))->toBe('2026-07-29T10:00:00+00:00');
});

it('returns the paginated envelope with a stable meta shape', function () {
    Route::middleware('api')->get('/api/v1/_test/paginated', function () {
        $controller = new class extends App\Http\Controllers\Api\V1\BaseController
        {
            public function run()
            {
                $paginator = new Illuminate\Pagination\LengthAwarePaginator(
                    items: collect([['id' => 1], ['id' => 2]]),
                    total: 12,
                    perPage: 2,
                    currentPage: 1,
                );

                return $this->paginated($paginator);
            }
        };

        return $controller->run();
    });

    $response = $this->getJson('/api/v1/_test/paginated');

    $response->assertOk();

    expect($response)->toBePaginatedEnvelope();
    expect($response->json('meta'))->toBe([
        'current_page' => 1,
        'per_page' => 2,
        'total' => 12,
        'last_page' => 6,
    ]);
});
