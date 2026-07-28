<?php

declare(strict_types=1);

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
    Route::middleware('throttle:60,1')->group(function (): void {
        // M1: auth + catalog + school dropdown
    });

    /*
    |----------------------------------------------------------------------
    | Student
    |----------------------------------------------------------------------
    */
    Route::middleware(['auth:sanctum', 'role:student'])->group(function (): void {
        // M3: feed + answers    M4: progress + rewards    M5: leaderboards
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
            // M1: geography + taxonomy    M2: questions    M5: reports
        });
});
