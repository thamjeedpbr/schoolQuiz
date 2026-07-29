<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Admin\QuestionController;
use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\ProgressController;
use App\Http\Controllers\Api\V1\RewardController;
use App\Http\Controllers\Api\V1\PingController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1
|--------------------------------------------------------------------------
| Grouped by middleware stack so route files stay declarative:
|
|   public   - unauthenticated (auth, catalog lookups, school dropdown)
|   student  - auth:sanctum + role:student
|   admin    - auth:sanctum + role:admin|content_editor, prefixed /admin
*/

Route::prefix('v1')->name('api.v1.')->group(function (): void {

    Route::get('ping', PingController::class)->name('ping');

    /*
    |----------------------------------------------------------------------
    | Public
    |----------------------------------------------------------------------
    */
    Route::middleware('throttle:30,1')->group(function (): void {
        Route::post('auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
    });

    Route::prefix('catalog')->name('catalog.')->group(function (): void {
        Route::get('grades', [CatalogController::class, 'grades'])->name('grades');
        Route::get('mediums', [CatalogController::class, 'mediums'])->name('mediums');
        Route::get('exam-categories', [CatalogController::class, 'examCategories'])->name('exam-categories');
        Route::get('subjects', [CatalogController::class, 'subjects'])->name('subjects');
        Route::get('states', [CatalogController::class, 'states'])->name('states');
        Route::get('districts', [CatalogController::class, 'districts'])->name('districts');
        Route::get('sub-districts', [CatalogController::class, 'subDistricts'])->name('sub-districts');
        Route::get('schools', [CatalogController::class, 'schools'])->name('schools');
    });

    /*
    |----------------------------------------------------------------------
    | Authenticated
    |----------------------------------------------------------------------
    */
    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
        Route::patch('me/profile', [AuthController::class, 'updateProfile'])->name('me.profile.update');
    });

    /*
    |----------------------------------------------------------------------
    | Student
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'role:student'])->group(function (): void {
        Route::get('feed/next', [FeedController::class, 'next'])->name('feed.next');
        Route::post('answers', [FeedController::class, 'answer'])->name('answers.store');
        Route::get('me/review', [FeedController::class, 'review'])->name('me.review');

        Route::get('me/progress', [ProgressController::class, 'progress'])->name('me.progress');
        Route::get('me/stats', [ProgressController::class, 'stats'])->name('me.stats');
        Route::get('me/badges', [ProgressController::class, 'badges'])->name('me.badges');

        Route::get('rewards', [RewardController::class, 'index'])->name('rewards.index');
        Route::post('rewards/daily/claim', [RewardController::class, 'claimDaily'])->name('rewards.daily.claim');

        // M5: leaderboards
    });

    /*
    |----------------------------------------------------------------------
    | Admin
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'role:admin|content_editor'])
        ->prefix('admin')
        ->name('admin.')
        ->group(function (): void {
            Route::apiResource('questions', QuestionController::class);
            Route::post('questions/{question}/activate', [QuestionController::class, 'activate'])
                ->name('questions.activate');
            Route::post('questions/{question}/link-translation', [QuestionController::class, 'linkTranslation'])
                ->name('questions.link-translation');
            Route::post('questions-bulk-status', [QuestionController::class, 'bulkStatus'])
                ->name('questions.bulk-status');

            // M5: reports
        });
});
