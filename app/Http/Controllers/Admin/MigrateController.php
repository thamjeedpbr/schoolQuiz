<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Runs the pending database migrations (`php artisan migrate --force`) from the
 * browser, for a server with no shell to run it on.
 *
 * Only ever `migrate`: nothing here can roll back, refresh or seed. Answers in
 * plain text with the migrator's own output, so a failure is read, not guessed.
 */
final class MigrateController extends AdminController
{
    public function __invoke(): Response
    {
        try {
            $exitCode = Artisan::call('migrate', ['--force' => true]);
            $output = Artisan::output();
        } catch (Throwable $e) {
            report($e);
            $exitCode = 1;
            $output = 'Migration failed: '.$e->getMessage();
        }

        return response(trim($output)."\n", $exitCode === 0 ? 200 : 500)
            ->header('Content-Type', 'text/plain; charset=UTF-8')
            ->header('Cache-Control', 'no-store');
    }
}
