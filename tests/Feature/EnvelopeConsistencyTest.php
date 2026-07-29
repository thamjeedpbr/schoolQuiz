<?php

declare(strict_types=1);

use App\Models\Question;
use Database\Seeders\ExamCategorySeeder;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\GeographySeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\TaxonomySeeder;
use Illuminate\Support\Facades\Route;

/**
 * The response envelope is a contract with the Flutter app: every reply is one of
 * three shapes and nothing else. Endpoints get added constantly, so this sweeps
 * every registered route rather than checking a hand-written list that would drift.
 */
beforeEach(function () {
    $this->seed(RoleSeeder::class);
    $this->seed(GeographySeeder::class);
    $this->seed(TaxonomySeeder::class);
    $this->seed(ExamCategorySeeder::class);
    $this->seed(GamificationSeeder::class);
});

/** @return list<string> every GET route under api/v1 that needs no parameters */
function apiGetRoutes(): array
{
    return collect(Route::getRoutes())
        ->filter(fn ($route): bool => in_array('GET', $route->methods(), true)
            && str_starts_with($route->uri(), 'api/v1')
            && ! str_contains($route->uri(), '{'))
        ->map(fn ($route): string => '/'.$route->uri())
        ->values()
        ->all();
}

it('covers every parameterless GET route', function () {
    // A guard on the sweep itself: if route discovery silently returned nothing,
    // the tests below would pass while checking absolutely nothing.
    expect(apiGetRoutes())->not->toBeEmpty()
        ->and(count(apiGetRoutes()))->toBeGreaterThan(8);
});

it('answers every GET route in the success envelope', function () {
    $student = makeStudent(4);
    Question::factory()->count(3)->inGrade(4)->subject('MATHS')->withOptions()->create();

    $checked = 0;

    foreach (apiGetRoutes() as $uri) {
        $response = actingAsStudent($student)->getJson($uri);

        // A few legitimately report "nothing here" - an empty question pool, or a
        // board the student is not part of. Those must still be a valid envelope.
        if ($response->status() >= 400) {
            expect($response->json())->toHaveKeys(['success', 'message', 'error_code'], "{$uri} error shape")
                ->and($response->json('success'))->toBeFalse("{$uri} success flag");

            $checked++;

            continue;
        }

        $response->assertOk();

        expect($response->json())->toHaveKeys(['success', 'data'], "{$uri} success shape")
            ->and($response->json('success'))->toBeTrue("{$uri} success flag");

        // Paginated responses carry the same four meta keys everywhere.
        $meta = $response->json('meta');

        if (is_array($meta) && array_key_exists('current_page', $meta)) {
            expect($meta)->toHaveKeys(['current_page', 'per_page', 'total', 'last_page'], "{$uri} meta");
        }

        $checked++;
    }

    expect($checked)->toBe(count(apiGetRoutes()));
});

it('uses the error envelope for every failure mode', function (string $method, string $uri, int $status, string $code) {
    $response = $this->json($method, $uri);

    $response->assertStatus($status);

    expect($response->json())->toHaveKeys(['success', 'message', 'error_code'])
        ->and($response->json('success'))->toBeFalse()
        ->and($response->json('error_code'))->toBe($code);
})->with([
    'unknown route' => ['GET', '/api/v1/no-such-thing', 404, 'NOT_FOUND'],
    'unauthenticated' => ['GET', '/api/v1/feed/next', 401, 'UNAUTHENTICATED'],
    'validation' => ['POST', '/api/v1/auth/login', 422, 'VALIDATION_ERROR'],
    'wrong method' => ['DELETE', '/api/v1/ping', 405, 'METHOD_NOT_ALLOWED'],
]);

it('returns the error envelope when a student is required but not chosen', function () {
    $account = makeStudent(4)->account;
    $token = app(App\Actions\IssueStudentToken::class)($account);

    $response = $this->withHeader('Authorization', "Bearer {$token}")->getJson('/api/v1/me/progress');

    expect($response)->toBeErrorEnvelope('NO_STUDENT_SELECTED');
});

it('returns the error envelope when rate limited', function () {
    // The auth limiter is the tightest, so it is the cheapest to trip.
    for ($i = 0; $i < 12; $i++) {
        $response = $this->postJson('/api/v1/auth/login', [
            'login' => 'nobody@example.com',
            'password' => 'wrong',
        ]);

        if ($response->status() === 429) {
            expect($response)->toBeErrorEnvelope('TOO_MANY_REQUESTS');

            return;
        }
    }

    $this->fail('The auth rate limiter never engaged.');
});

it('never exposes an internal error message in production', function () {
    Route::middleware('api')->get('/api/v1/_test/boom', function (): never {
        throw new RuntimeException('database credentials are hunter2');
    });

    config()->set('app.debug', false);

    $response = $this->getJson('/api/v1/_test/boom');

    $response->assertStatus(500);

    expect($response)->toBeErrorEnvelope('SERVER_ERROR')
        ->and($response->getContent())->not->toContain('hunter2');
});
