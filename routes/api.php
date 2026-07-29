<?php

declare(strict_types=1);

use App\Http\Controllers\Api\V1\Auth\AuthController;
use App\Http\Controllers\Api\V1\CatalogController;
use App\Http\Controllers\Api\V1\FeedController;
use App\Http\Controllers\Api\V1\LeaderboardController;
use App\Http\Controllers\Api\V1\ProgressController;
use App\Http\Controllers\Api\V1\StudentController;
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
    Route::middleware('throttle:auth')->group(function (): void {
        Route::post('auth/register', [AuthController::class, 'register'])->name('auth.register');
        Route::post('auth/login', [AuthController::class, 'login'])->name('auth.login');
    });

    Route::middleware('throttle:public')->prefix('catalog')->name('catalog.')->group(function (): void {
        Route::get('grades', [CatalogController::class, 'grades'])->name('grades');
        Route::get('mediums', [CatalogController::class, 'mediums'])->name('mediums');
        Route::get('exam-categories', [CatalogController::class, 'examCategories'])->name('exam-categories');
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
    Route::middleware(['auth:sanctum', 'throttle:api'])->group(function (): void {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');

        // Student-specific: it narrows to the current student's class and renders
        // in their medium, so it cannot be a public lookup.
        Route::get('catalog/subjects', [CatalogController::class, 'subjects'])->name('catalog.subjects');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        /*
        |------------------------------------------------------------------
        | Students on this account
        |------------------------------------------------------------------
        | Account-level: these work with any token, because they are how the
        | app discovers and switches between children.
        */
        Route::get('students', [StudentController::class, 'index'])->name('students.index');
        Route::post('students', [StudentController::class, 'store'])->name('students.store');
        Route::get('students/{student}', [StudentController::class, 'show'])->name('students.show');
        Route::patch('students/{student}', [StudentController::class, 'update'])->name('students.update');
        Route::delete('students/{student}', [StudentController::class, 'destroy'])->name('students.destroy');
        // Switching child = getting a token bound to them.
        Route::post('students/{student}/token', [StudentController::class, 'token'])->name('students.token');
        Route::post('students/{student}/default', [StudentController::class, 'makeDefault'])->name('students.default');
    });

    /*
    |----------------------------------------------------------------------
    | Student
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'role:student', 'throttle:api'])->group(function (): void {
        // The two hot paths get their own budgets.
        Route::get('feed/next', [FeedController::class, 'next'])
            ->middleware('throttle:feed')->name('feed.next');
        Route::post('answers', [FeedController::class, 'answer'])
            ->middleware('throttle:answers')->name('answers.store');

        Route::get('me/review', [FeedController::class, 'review'])->name('me.review');

        Route::get('me/progress', [ProgressController::class, 'progress'])->name('me.progress');
        Route::get('me/stats', [ProgressController::class, 'stats'])->name('me.stats');
        Route::get('me/badges', [ProgressController::class, 'badges'])->name('me.badges');

        Route::get('rewards', [RewardController::class, 'index'])->name('rewards.index');
        Route::post('rewards/daily/claim', [RewardController::class, 'claimDaily'])->name('rewards.daily.claim');

        Route::get('leaderboards', [LeaderboardController::class, 'index'])->name('leaderboards.index');
        Route::get('toppers', [LeaderboardController::class, 'toppers'])->name('toppers.index');
        Route::get('me/rank', [LeaderboardController::class, 'myRank'])->name('me.rank');
    });

    // Administration is not part of this API - it is a Blade panel served under
    // /admin by routes/web.php, using session auth rather than tokens.
});
