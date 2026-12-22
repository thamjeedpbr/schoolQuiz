<?php

declare(strict_types=1);

use App\Actions\StartTrial;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;

/**
 * Every account that existed before subscriptions did gets a trial.
 *
 * Without this they would all read as lapsed the moment the code deploys - which
 * is technically consistent (absent entitlement is not full entitlement) and
 * completely unacceptable to somebody who paid nothing because there was nothing
 * to pay for.
 *
 * Administrators are skipped: they have no students and answer no questions.
 */
return new class extends Migration
{
    public function up(): void
    {
        // The plans have to exist first; a fresh install seeds them before any
        // account exists, so this loop simply finds nothing.
        if (! app(\Illuminate\Database\Schema\Builder::class)->hasTable('plans')) {
            return;
        }

        $startTrial = app(StartTrial::class);

        User::query()
            ->whereHas('students')
            ->whereDoesntHave('subscriptions')
            ->chunkById(200, function ($accounts) use ($startTrial): void {
                foreach ($accounts as $account) {
                    $startTrial($account);
                }
            });
    }

    public function down(): void
    {
        // Nothing: the subscriptions table is dropped by the migration that made it.
    }
};
